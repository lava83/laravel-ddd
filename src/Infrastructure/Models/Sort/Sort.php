<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Models\Sort;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\Paginator;
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Enums\SortDirection;
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Exceptions\RelationNotSortable;
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Exceptions\SortNotApplicable;
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Exceptions\SortNotValid;
use Lava83\LaravelDdd\Infrastructure\Pagination\SortedCursorPaginator;

/**
 * The order of a list: the fields a client asked for, then the key of the
 * list as the tie-breaker, so the order is unique, as cursor pagination needs.
 * The order ends early at a field that is unique already: the key itself or a
 * field declared unique that never holds NULL.
 *
 * The key follows the direction of the last field, so an index on that field
 * serves the order in both directions: the index carries the key ascending,
 * and read backwards, descending.
 *
 * A field is a column of the list model or a column of a to-one relation
 * under a name of its own. A field that may be NULL (a nullable column, every
 * relation field) sorts NULL as the greatest value, last ascending and first
 * descending, on every database. Only {@see self::paginate()} pages over it:
 * Laravel's cursor pagination compares with `>` and `<`, which never match
 * NULL.
 *
 * The request produces it and the read query applies it, so both use the one
 * key the request declares.
 */
final readonly class Sort
{
    /**
     * The alias a relation field is selected as, followed by its name.
     */
    public const string RELATION_ALIAS_PREFIX = 'laravel_ddd_sort_';

    /**
     * @param  list<SortField>  $fields
     * @param  list<string>  $unique
     */
    private function __construct(
        private string $key,
        private array $fields,
        private array $unique = [],
    ) {}

    /**
     * The order of a list without a requested sort: the key ascending.
     */
    public static function byKey(string $key): self
    {
        return new self($key, []);
    }

    /**
     * Parse the fields a client asked for, e.g. `['-created_at', 'email']`.
     * A leading `-` means descending, and the first field sorts first.
     *
     * @param  array<array-key, mixed>  $fields
     * @param  list<string>  $allowed  the fields a client may sort by: columns of the list model and names of `$relations`
     * @param  list<string>  $unique  the sortable columns that are unique per row, e.g. `email` with a unique index
     * @param  list<string>  $nullable  the sortable columns that may hold NULL
     * @param  array<string, string>  $relations  the sortable fields that are a column of a to-one relation, by name: `['personnel_number' => 'profile.personnel_number']`
     * @param  list<string>  $joined  the names of `$relations` that page the list through a join when it is sorted by them first, see {@see self::paginate()}
     *
     * @throws SortNotValid
     * @throws RelationNotSortable a path of `$relations` is not `relation.column`, or a name of `$joined` is not one of `$relations`
     */
    public static function fromArray(
        array $fields,
        array $allowed,
        string $key,
        array $unique = [],
        array $nullable = [],
        array $relations = [],
        array $joined = [],
    ): self {
        // Every declared path, not only the requested ones, so a wrong one fails on any sort.
        foreach ($relations as $name => $path) {
            if (preg_match('/^[^.]+\.[^.]+$/', $path) !== 1) {
                throw RelationNotSortable::malformedPath($name, $path);
            }
        }

        foreach ($joined as $name) {
            if (! array_key_exists($name, $relations)) {
                throw RelationNotSortable::joinedWithoutRelation($name);
            }
        }

        $parsed = [];

        foreach ($fields as $field) {
            if (! is_string($field)) {
                throw SortNotValid::malformedField($field);
            }

            $column = str_starts_with($field, '-') ? substr($field, 1) : $field;

            if ($column === '') {
                throw SortNotValid::malformedField($field);
            }

            if (! in_array($column, $allowed, true)) {
                throw SortNotValid::unknownField($column, $allowed);
            }

            if (array_key_exists($column, $parsed)) {
                throw SortNotValid::duplicateField($column);
            }

            $parsed[$column] = new SortField(
                $column,
                $column === $field ? SortDirection::Ascending : SortDirection::Descending,
                in_array($column, $nullable, true),
                $relations[$column] ?? null,
                in_array($column, $joined, true),
            );
        }

        return new self($key, array_values($parsed), $unique);
    }

    public function key(): string
    {
        return $this->key;
    }

    /**
     * The same sort with every relation field as a correlated subquery, for a
     * query that narrows the list to few rows: see {@see self::paginate()}.
     * The order and the cursors stay the same.
     */
    public function withoutJoin(): self
    {
        return new self(
            $this->key,
            array_map(fn (SortField $field): SortField => $field->withoutJoin(), $this->fields),
            $this->unique,
        );
    }

    /**
     * The fields the client asked for, without the key tie-breaker.
     *
     * @return list<SortField>
     */
    public function fields(): array
    {
        return $this->fields;
    }

    /**
     * The order columns as applied: the fields up to the first that is unique,
     * the key or a unique field that is not nullable, as the fields after it
     * never decide. Without such a field, all fields, then the key in the
     * direction of the last one, ascending without fields.
     *
     * @return list<SortField>
     */
    public function orders(): array
    {
        $orders = [];

        foreach ($this->fields as $field) {
            $orders[] = $field;

            if ($field->column() === $this->key || (in_array($field->column(), $this->unique, true) && ! $field->isNullable())) {
                return $orders;
            }
        }

        $last = $this->fields === [] ? null : $this->fields[array_key_last($this->fields)];

        return [...$orders, new SortField($this->key, $last?->direction() ?? SortDirection::Ascending)];
    }

    /**
     * The parameters a cursor of this order carries: one per order column,
     * named as the column or the relation field.
     *
     * @return list<string>
     */
    public function cursorParameters(): array
    {
        return array_map(fn (SortField $field): string => $field->column(), $this->orders());
    }

    /**
     * The parameters a cursor of this order may carry as NULL.
     *
     * @return list<string>
     */
    public function nullableCursorParameters(): array
    {
        return array_values(array_map(
            fn (SortField $field): string => $field->column(),
            array_filter($this->orders(), fn (SortField $field): bool => $field->isNullable()),
        ));
    }

    /**
     * Order `$query` by {@see self::orders()}, replacing any order it had. The
     * columns stay unqualified, so the cursor parameters are named exactly as
     * {@see self::cursorParameters()} says.
     *
     * For `cursorPaginate()` after it, so only for an order without a field
     * that may be NULL. Page such an order with {@see self::paginate()}.
     *
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @return EloquentBuilder<TModel>
     *
     * @throws SortNotApplicable a field of the order may be NULL
     */
    public function apply(EloquentBuilder $query): EloquentBuilder
    {
        foreach ($this->orders() as $field) {
            if ($field->isNullable()) {
                throw SortNotApplicable::nullableField($field->column());
            }
        }

        $query->reorder();

        foreach ($this->orders() as $field) {
            $query->orderBy($field->column(), $field->direction()->value);
        }

        return $query;
    }

    /**
     * One page of `$query` in this order, as `cursorPaginate()` would return
     * it, for every kind of field. The cursor constraint is built here: after
     * a value, a nullable field also matches NULL where NULL comes later, and
     * after NULL, it matches NULL and then the next field.
     *
     * A relation field is selected as {@see self::RELATION_ALIAS_PREFIX} and
     * its name, the cursor value is read from there. The columns of the list
     * model stay as they are.
     *
     * A relation field is a correlated subquery, which the database evaluates
     * and sorts for every row of the list. A list sorted first by a relation
     * field declared as joined is paged through a join instead, read in the
     * order of the related table's index: fast on a large list, slow on one
     * that filters narrow to few rows, see {@see RelationSortJoin}. Both give
     * the same pages and take the same cursors. That form leaves `$query`
     * untouched and runs several queries per page.
     *
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @param  Cursor|string|null  $cursor  the cursor, or null for the one of the current request under `$cursorName`
     * @return SortedCursorPaginator<int, TModel>
     *
     * @throws RelationNotSortable a relation field is not a BelongsTo or HasOne of the list model
     */
    public function paginate(EloquentBuilder $query, int $perPage, string $cursorName = 'cursor', Cursor|string|null $cursor = null): SortedCursorPaginator
    {
        if (! $cursor instanceof Cursor) {
            $cursor = is_string($cursor) ? Cursor::fromEncoded($cursor) : CursorPaginator::resolveCurrentCursor($cursorName);
        }

        // A previous page is read backwards from the cursor, and the paginator turns it round again.
        $orders = $cursor?->pointsToPreviousItems() === true
            ? array_map(fn (SortField $field): SortField => $field->reversed(), $this->orders())
            : $this->orders();

        $join = $orders[0]->isJoined() ? RelationSortJoin::for($query, $orders[0]) : null;

        if ($join !== null) {
            $items = $join->rows($query, $orders, $perPage + 1, $cursor);
        } else {
            $query->reorder();
            SortQuery::apply($query, $orders, $cursor);

            $items = $query->limit($perPage + 1)->get();
        }

        return new SortedCursorPaginator($items, $perPage, $cursor, [
            'path' => Paginator::resolveCurrentPath(),
            'cursorName' => $cursorName,
            'parameters' => $this->cursorParameters(),
            'nullableParameters' => $this->nullableCursorParameters(),
            'parameterAttributes' => SortQuery::attributes($orders),
        ]);
    }
}
