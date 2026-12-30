<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Models\Sort;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Pagination\Cursor;
use Lava83\LaravelDdd\Infrastructure\Models\CrossDatabaseTables;
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Enums\SortDirection;
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Exceptions\RelationNotSortable;

/**
 * Pages a list that is sorted by a relation field first through a join, in
 * the order {@see RelationSortValue} gives: by the smallest value among the
 * related rows, NULL as the greatest value, then by the other fields.
 *
 * The subquery of {@see RelationSortValue} runs for every row of the list,
 * and the database sorts them all before it returns a page. The join reads
 * the related table in the order of its index on the column, looks up the
 * list rows of each value and stops when the page is full. That is fast on a
 * large list and slow on one its filters narrow to few rows, as the index is
 * then read far to find a row that passes them.
 *
 * The related rows are a derived table that names its columns after the
 * package, so an unqualified column in a filter of the list stays
 * unambiguous, and the list selects its own columns. On MySQL and MariaDB the
 * derived table comes first and the list is joined with STRAIGHT_JOIN: left
 * alone, their optimizer starts at the list and sorts the whole join.
 *
 * The index serves an order by the value alone. Ordering by the value and
 * then by a column of the list, as a unique order needs, makes the database
 * sort the whole join again. So a page is read in steps, each of them a
 * range of the index:
 *
 * 1. the rows that tie with the cursor row in the value, after it in the other fields;
 * 2. the boundary: the value of the row that would be the last of the page, ordered by the value alone;
 * 3. the rows between the cursor value and the boundary, fewer than a page, so sorting them is cheap;
 * 4. the rows of the boundary value in the order of the other fields, until the page is full.
 *
 * The list rows without a value, with no related row or none that holds one,
 * are a part of their own: a LEFT JOIN that keeps the rows without a match,
 * in the order of the other fields. It comes after the values ascending and
 * before them descending.
 *
 * Whether two values tie is for the database to say, by the collation of the
 * column. No step compares values in PHP.
 *
 * @internal used by {@see Sort}
 */
final readonly class RelationSortJoin
{
    private const string TABLE = 'laravel_ddd_sort_join';

    private const string SMALLER = 'laravel_ddd_sort_join_smaller';

    private const string KEY = 'laravel_ddd_sort_join_key';

    private const string VALUE = 'laravel_ddd_sort_join_value';

    private const string ID = 'laravel_ddd_sort_join_id';

    /**
     * @param  BelongsTo<*, *, *>|HasOne<*, *, *>  $relation  without the constraint to one parent
     * @param  string  $column  the column of the related model
     * @param  string  $alias  the attribute the list selects the value as
     */
    private function __construct(
        private BelongsTo|HasOne $relation,
        private string $column,
        private string $alias,
    ) {}

    /**
     * The join for a relation field, or null for a one-of-many HasOne: its
     * relation groups the related table, so no index can drive the join, and
     * the subquery serves it.
     *
     * @param  EloquentBuilder<*>  $list
     *
     * @throws RelationNotSortable the relation is unknown or not to-one
     */
    public static function for(EloquentBuilder $list, SortField $field): ?self
    {
        // Sort::fromArray() has checked the path already.
        [$name, $column] = explode('.', (string) $field->relation(), 2);
        $relation = RelationSortValue::relation($list, $field->column(), $name);

        if ($relation instanceof HasOne && $relation->isOneOfMany()) {
            return null;
        }

        return new self($relation, $column, Sort::RELATION_ALIAS_PREFIX.$field->column());
    }

    /**
     * The next `$limit` rows of `$query` after the cursor, which stays as it
     * is: every step runs on a copy. Eager loads and the callbacks of the
     * query apply once, to all rows.
     *
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @param  non-empty-list<SortField>  $orders  the joined field, then the other fields of the order
     * @return EloquentCollection<int, TModel>
     *
     * @throws RelationNotSortable another relation field of the order is not a BelongsTo or HasOne of the list model
     */
    public function rows(EloquentBuilder $query, array $orders, int $limit, ?Cursor $cursor): EloquentCollection
    {
        $leading = $orders[0];
        $rest = array_slice($orders, 1);
        $ascending = $leading->direction() === SortDirection::Ascending;
        // A cursor without a value stands in the rows without one.
        $inMissing = $cursor !== null && $cursor->parameter($leading->column()) === null;
        $models = [];

        // NULL is the greatest value: descending, the rows without a value come first.
        if (! $ascending && ($cursor === null || $inMissing)) {
            $models = $this->missing($query, $rest, $cursor, $limit);
        }

        if (count($models) < $limit && ! ($ascending && $inMissing)) {
            // Descending, the values follow the rows without one from their start, whatever the cursor holds.
            $models = [...$models, ...$this->present($query, $leading, $rest, $inMissing ? null : $cursor, $limit - count($models))];
        }

        if ($ascending && count($models) < $limit) {
            $models = [...$models, ...$this->missing($query, $rest, $inMissing ? $cursor : null, $limit - count($models))];
        }

        if ($models !== []) {
            $models = $query->eagerLoadRelations($models);
        }

        return $query->applyAfterQueryCallbacks($query->getModel()->newCollection($models));
    }

    /**
     * The rows with a value after the cursor, in the order of the value and
     * then of the other fields.
     *
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @param  list<SortField>  $rest
     * @return list<TModel>
     */
    private function present(EloquentBuilder $query, SortField $leading, array $rest, ?Cursor $cursor, int $limit): array
    {
        $after = $cursor?->parameter($leading->column());
        $models = $cursor === null ? [] : $this->tied($query, $rest, $after, $cursor, $limit);

        // Once, unless rows vanish between the steps: then the next values fill the page.
        while (count($models) < $limit) {
            $needed = $limit - count($models);
            $boundary = $this->boundary($query, $leading, $after, $needed - 1);

            $models = [...$models, ...$this->between($query, $leading, $rest, $after, $boundary, $needed)];

            // No row that far: the values end before the page is full.
            if ($boundary === null) {
                break;
            }

            if (count($models) < $limit) {
                $models = [...$models, ...$this->tied($query, $rest, $boundary, null, $limit - count($models))];
            }

            $after = $boundary;
        }

        return $models;
    }

    /**
     * The value of the row `$offset` rows after `$after`, ordered by the
     * value alone, which the index serves: null if the values end before.
     *
     * @param  EloquentBuilder<*>  $query
     */
    private function boundary(EloquentBuilder $query, SortField $leading, mixed $after, int $offset): mixed
    {
        $probe = $query->clone();

        $this->join($probe);
        self::range($probe, $leading, $after, null);

        $base = $probe->toBase();
        $base->columns = null;
        $base->setBindings([], 'select');

        return $base->reorder()
            ->orderBy(self::TABLE.'.'.self::VALUE, $leading->direction()->value)
            ->offset($offset)
            ->value(self::TABLE.'.'.self::VALUE);
    }

    /**
     * The rows whose value lies between `$after` and `$boundary`, both
     * excluded, null for no bound. Bounded on both sides, they are fewer than
     * a page, so the database sorts few rows by the value and the other
     * fields.
     *
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @param  list<SortField>  $rest
     * @return list<TModel>
     */
    private function between(EloquentBuilder $query, SortField $leading, array $rest, mixed $after, mixed $boundary, int $limit): array
    {
        $page = $this->page($query, $rest, null, $leading->direction());

        $this->join($page);
        self::range($page, $leading, $after, $boundary);

        return self::models($page, $limit);
    }

    /**
     * The rows of one value in the order of the other fields, after the
     * cursor row if there is one.
     *
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @param  list<SortField>  $rest
     * @return list<TModel>
     */
    private function tied(EloquentBuilder $query, array $rest, mixed $value, ?Cursor $cursor, int $limit): array
    {
        $page = $this->page($query, $rest, $cursor);

        $this->join($page);
        $page->where(self::TABLE.'.'.self::VALUE, '=', $value);

        return self::models($page, $limit);
    }

    /**
     * The rows without a value in the order of the other fields, after the
     * cursor row if there is one. A LEFT JOIN that keeps the rows without a
     * match: MariaDB reads the list in the order of its key for it and stops
     * at the limit, where it materialises a NOT EXISTS.
     *
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @param  list<SortField>  $rest
     * @return list<TModel>
     */
    private function missing(EloquentBuilder $query, array $rest, ?Cursor $cursor, int $limit): array
    {
        $page = $this->page($query, $rest, $cursor);

        $page->leftJoinSub($this->values($query), self::TABLE, self::TABLE.'.'.self::KEY, '=', $this->listKey());
        $page->whereNull(self::TABLE.'.'.self::KEY);

        return self::models($page, $limit);
    }

    /**
     * A copy of the list query that selects the columns of the list and the
     * value, ordered by the value if asked to and then by the other fields,
     * after the cursor row in those.
     *
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @param  list<SortField>  $rest
     * @return EloquentBuilder<TModel>
     */
    private function page(EloquentBuilder $query, array $rest, ?Cursor $cursor, ?SortDirection $valueOrder = null): EloquentBuilder
    {
        $page = $query->clone();
        $page->reorder();

        if ($valueOrder !== null) {
            $page->orderBy(self::TABLE.'.'.self::VALUE, $valueOrder->value);
        }

        // Before the join: a relation field among the other fields reads the table of the list from the query.
        SortQuery::apply($page, $rest, $cursor);

        // As withAggregate() does: without it, the list would select the value alone.
        if ($page->getQuery()->columns === null) {
            $page->select($page->qualifyColumn('*'));
        }

        $page->addSelect(self::TABLE.'.'.self::VALUE.' as '.$this->alias);

        return $page;
    }

    /**
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $page
     * @return list<TModel>
     */
    private static function models(EloquentBuilder $page, int $limit): array
    {
        $page->limit($limit);

        // Not get(): the relations are loaded once, for the rows of all steps.
        return array_values($page->applyScopes()->getModels());
    }

    /**
     * Puts the related rows that hold a value in front of the list and joins
     * the list to them, so MySQL and MariaDB read the related table first.
     * Of several related rows of one list row, as a HasOne with constraints
     * can match, only the one with the smallest value joins, the one with
     * the smallest key among equal values.
     *
     * @param  EloquentBuilder<*>  $page
     */
    private function join(EloquentBuilder $page): void
    {
        $base = $page->getQuery();
        $grammar = $base->getGrammar();
        $values = $this->values($page);
        $straight = in_array($page->getModel()->getConnection()->getDriverName(), ['mysql', 'mariadb'], true);

        $base->from = new Expression(sprintf(
            '(%s) as %s %s %s on %s = %s',
            $values->toSql(),
            $grammar->wrapTable(self::TABLE),
            $straight ? 'straight_join' : 'inner join',
            $grammar->wrapTable($base->from),
            $grammar->wrap(self::TABLE.'.'.self::KEY),
            $grammar->wrap($this->listKey()),
        ));
        $base->setBindings([...$values->getBindings(), ...$base->getRawBindings()['from']], 'from');

        if (! $this->relation instanceof HasOne) {
            return;
        }

        $own = fn (string $column): string => self::TABLE.'.'.$column;
        $other = fn (string $column): string => self::SMALLER.'.'.$column;

        // Matched by the key of the list, not of the joined row: MariaDB then checks it after the filters of the list.
        $page->whereNotExists(
            $base->newQuery()
                ->fromSub($this->values($page), self::SMALLER)
                ->whereColumn($other(self::KEY), '=', $this->listKey())
                ->where(fn (QueryBuilder $smaller) => $smaller
                    ->whereColumn($other(self::VALUE), '<', $own(self::VALUE))
                    ->orWhere(fn (QueryBuilder $equal) => $equal
                        ->whereColumn($other(self::VALUE), '=', $own(self::VALUE))
                        ->whereColumn($other(self::ID), '<', $own(self::ID)))),
        );
    }

    /**
     * @param  EloquentBuilder<*>  $page
     */
    private static function range(EloquentBuilder $page, SortField $leading, mixed $after, mixed $boundary): void
    {
        $ascending = $leading->direction() === SortDirection::Ascending;

        if ($after !== null) {
            $page->where(self::TABLE.'.'.self::VALUE, $ascending ? '>' : '<', $after);
        }

        if ($boundary !== null) {
            $page->where(self::TABLE.'.'.self::VALUE, $ascending ? '<' : '>', $boundary);
        }
    }

    /**
     * The related rows that hold a value: the key the list joins on, the
     * value, and for a HasOne the key of the related row. Built from the
     * relation, so the constraints of the relation method and the global
     * scopes of the related model apply, and a row a soft-delete scope hides
     * is not among them.
     *
     * @param  EloquentBuilder<*>  $list
     */
    private function values(EloquentBuilder $list): QueryBuilder
    {
        $related = $this->relation->getRelated();
        $value = $related->qualifyColumn($this->column);
        $query = $this->relation->getQuery()->clone()->toBase();

        $query->reorder();
        $query->limit = null;
        $query->offset = null;

        // select() drops what a global scope of the related model selected, with its bindings.
        $query->select([
            ($this->relation instanceof BelongsTo ? $this->relation->getQualifiedOwnerKeyName() : $this->relation->getQualifiedForeignKeyName()).' as '.self::KEY,
            $value.' as '.self::VALUE,
        ]);

        if ($this->relation instanceof HasOne) {
            $query->addSelect($related->getQualifiedKeyName().' as '.self::ID);
        }

        $query->whereNotNull($value);

        if (CrossDatabaseTables::onOtherConnection($list->getModel(), $related)) {
            CrossDatabaseTables::qualify($query, $list->getModel()->getConnection()->getDatabaseName());
        }

        return $query;
    }

    /**
     * The column of the list that matches the key of the related rows.
     */
    private function listKey(): string
    {
        return $this->relation instanceof BelongsTo
            ? $this->relation->getQualifiedForeignKeyName()
            : $this->relation->getQualifiedParentKeyName();
    }
}
