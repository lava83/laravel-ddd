<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Models\Sort;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Enums\SortDirection;
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Exceptions\RelationNotSortable;

/**
 * Orders a list query by the order columns of a {@see Sort} and keeps the rows
 * after a cursor. A relation field is selected as its correlated subquery,
 * see {@see RelationSortValue}.
 *
 * @internal used by {@see Sort} and {@see RelationSortJoin}
 */
final class SortQuery
{
    /**
     * Adds `$orders` to the order of `$query`, and the cursor constraint for
     * them: after a value, a nullable field also matches NULL where NULL
     * comes later, and after NULL, it matches NULL and then the next field.
     *
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @param  list<SortField>  $orders
     *
     * @throws RelationNotSortable a relation field is not a BelongsTo or HasOne of the list model
     */
    public static function apply(EloquentBuilder $query, array $orders, ?Cursor $cursor): void
    {
        $operands = self::operands($query, $orders);
        $grammar = $query->getQuery()->getGrammar();
        // PostgreSQL sorts NULL as the greatest value already, and does not take an alias in an expression.
        $placeNulls = $query->getModel()->getConnection()->getDriverName() !== 'pgsql';

        foreach ($orders as $field) {
            $direction = $field->direction()->value;
            $column = $operands[$field->column()]['order'];

            if ($field->isNullable() && $placeNulls) {
                $query->orderByRaw('case when '.$grammar->wrap($column).' is null then 1 else 0 end '.$direction);
            }

            $query->orderBy($column, $direction);
        }

        if ($cursor !== null && $orders !== []) {
            self::whereAfter($query, $orders, $operands, $cursor);
        }
    }

    /**
     * The attribute a relation field is selected as, by the name of the
     * field: where the cursor value of such a field is read from.
     *
     * @param  list<SortField>  $orders
     * @return array<string, string>
     */
    public static function attributes(array $orders): array
    {
        $attributes = [];

        foreach ($orders as $field) {
            if ($field->relation() !== null) {
                $attributes[$field->column()] = Sort::RELATION_ALIAS_PREFIX.$field->column();
            }
        }

        return $attributes;
    }

    /**
     * What each order field is ordered and compared by: the column, see
     * {@see self::comparable()}, or for a relation field its alias and its
     * subquery, which is selected here.
     *
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @param  list<SortField>  $orders
     * @return array<string, array{order: string, compare: string, bindings: list<mixed>, attribute: string|null}>
     *
     * @throws RelationNotSortable
     */
    private static function operands(EloquentBuilder $query, array $orders): array
    {
        $grammar = $query->getQuery()->getGrammar();
        $operands = [];

        foreach ($orders as $field) {
            $relation = $field->relation();

            if ($relation === null) {
                $operands[$field->column()] = ['order' => $field->column(), 'compare' => self::comparable($query, $field->column()), 'bindings' => [], 'attribute' => null];

                continue;
            }

            $value = RelationSortValue::query($query, $field->column(), $relation);
            $alias = Sort::RELATION_ALIAS_PREFIX.$field->column();
            $sql = '('.$value->toSql().')';
            $bindings = $value->getBindings();

            // As withAggregate() does: without it, the list would select the relation field alone.
            if ($query->getQuery()->columns === null) {
                $query->select($query->qualifyColumn('*'));
            }

            $query->selectRaw($sql.' as '.$grammar->wrap($alias), $bindings);
            $operands[$field->column()] = ['order' => $alias, 'compare' => $sql, 'bindings' => $bindings, 'attribute' => $alias];
        }

        return $operands;
    }

    /**
     * What a field of the list is compared by in the cursor constraint: the
     * column, or what the select names so, e.g. the subquery of `withCount()`,
     * as a WHERE clause takes no alias. Resolved as Laravel's cursor
     * pagination does, so its limit applies here too: the bindings of such an
     * expression do not come along.
     *
     * @param  EloquentBuilder<*>  $query
     */
    private static function comparable(EloquentBuilder $query, string $column): string
    {
        $grammar = $query->getQuery()->getGrammar();

        foreach ($query->getQuery()->getColumns() as $selected) {
            $position = strripos($selected, ' as ');

            if ($position === false) {
                continue;
            }

            $alias = substr($selected, $position + 4);

            if ($alias === $column || $alias === $grammar->wrap($column)) {
                $original = substr($selected, 0, $position);

                return Str::contains($original, ['(', ')']) ? $original : $grammar->wrap($original);
            }
        }

        return $grammar->wrap($column);
    }

    /**
     * Keeps the rows after the cursor row: after its value in the first
     * field, or with its value and after it in the next field, down to the
     * last. NULL is the greatest value: after a value ascending comes NULL,
     * after NULL descending every value.
     *
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @param  non-empty-list<SortField>  $orders
     * @param  array<string, array{order: string, compare: string, bindings: list<mixed>, attribute: string|null}>  $operands
     */
    private static function whereAfter(EloquentBuilder $query, array $orders, array $operands, Cursor $cursor): void
    {
        $field = $orders[0];
        $rest = array_slice($orders, 1);
        ['compare' => $sql, 'bindings' => $bindings] = $operands[$field->column()];
        $value = $cursor->parameter($field->column());
        $ascending = $field->direction() === SortDirection::Ascending;

        $query->where(function (EloquentBuilder $query) use ($field, $rest, $operands, $cursor, $sql, $bindings, $value, $ascending): void {
            if ($value === null) {
                if (! $ascending) {
                    $query->whereRaw($sql.' is not null', $bindings);
                } elseif ($rest === []) {
                    // Nothing comes after NULL in the last field: an empty group would constrain nothing.
                    $query->whereRaw('0 = 1');
                }
            } else {
                $query->whereRaw($sql.($ascending ? ' > ?' : ' < ?'), [...$bindings, $value]);

                if ($ascending && $field->isNullable()) {
                    $query->orWhereRaw($sql.' is null', $bindings);
                }
            }

            if ($rest !== []) {
                $query->orWhere(function (EloquentBuilder $query) use ($rest, $operands, $cursor, $sql, $bindings, $value): void {
                    $value === null
                        ? $query->whereRaw($sql.' is null', $bindings)
                        : $query->whereRaw($sql.' = ?', [...$bindings, $value]);

                    self::whereAfter($query, $rest, $operands, $cursor);
                });
            }
        });
    }
}
