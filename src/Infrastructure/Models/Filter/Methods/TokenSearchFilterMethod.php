<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Models\Filter\Methods;

use Closure;
use Illuminate\Contracts\Database\Eloquent\SupportsPartialRelations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use IndexZer0\EloquentFiltering\Filter\Contracts\FilterMethod;
use IndexZer0\EloquentFiltering\Filter\Traits\FilterMethod\FilterContext\CustomFilter;
use Lava83\LaravelDdd\Infrastructure\Models\CrossDatabaseTables;
use Lava83\LaravelDdd\Infrastructure\Models\Filter\Enums\SearchMode;
use Lava83\LaravelDdd\Infrastructure\Models\Filter\Methods\Exceptions\RelationNotSearchable;

/**
 * Free-text search as an `indexzer0/eloquent-filtering` custom filter. Extend
 * it with the custom type and the searched columns, register it in
 * `eloquent-filtering.custom_filters`, allow it with `Filter::custom()` and
 * build it with `Filter\Builder::custom()`.
 *
 * The phrase is split on Unicode whitespace into tokens. Every token must
 * match (AND), and a token matches when any column matches (OR). Matching is
 * a LIKE with `!` as escape character, so `%`, `_` and `!` in a token are
 * literals on MySQL/MariaDB, SQLite and PostgreSQL alike. Case sensitivity
 * follows the column collation; PostgreSQL's LIKE is always case-sensitive.
 *
 * A token that is a whole number also matches the columns of
 * {@see self::exactIntegerColumns()} by `=`, in the OR group of that token.
 */
abstract class TokenSearchFilterMethod implements FilterMethod
{
    use CustomFilter;

    private const string ESCAPE = '!';

    /**
     * Named `$value`: eloquent-filtering passes the filter data to the
     * constructor by parameter name.
     */
    public function __construct(
        protected readonly string|int $value,
    ) {}

    /**
     * The searched columns: a column of the model (`email`) or a column of a
     * relation (`data.lastname`, `user.data.personalnr`). The part before the
     * last dot is the relation path. Its first relation may live on another
     * connection of the same database server, see {@see self::orWhereRelated()}.
     *
     * @return list<string>
     */
    abstract protected function columns(): array;

    /**
     * The integer columns a token matches exactly, by `=` instead of LIKE:
     * an id pasted into the search box. Named as {@see self::columns()}, a
     * column of the model (`id`) or of a relation (`user.id`).
     *
     * Only a token of ASCII digits within PHP's integer range is compared,
     * and it is bound as an integer; leading zeros are dropped (`007` is 7).
     * Any other token (`12abc`, `-12`, `1.0`, `1e3`, a longer digit string)
     * adds no comparison for these columns. The package decides that, never
     * the database: MySQL and MariaDB compare a number column with the string
     * `'12abc'` numerically, so it would match 12.
     *
     * @return list<string>
     */
    protected function exactIntegerColumns(): array
    {
        return [];
    }

    /**
     * {@see SearchMode::Prefix} can use a B-tree index, {@see SearchMode::Contains} scans.
     */
    protected function mode(): SearchMode
    {
        return SearchMode::Prefix;
    }

    /**
     * Tokens beyond this count are ignored.
     */
    protected function maxTokens(): int
    {
        return 5;
    }

    /**
     * Rejects a value that is neither an integer nor a UTF-8 string as a
     * malformed filter, instead of a TypeError in the constructor.
     *
     * @return array<string, array<int, string|Closure>>
     */
    public static function format(): array
    {
        return [
            'value' => [
                'present',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_int($value) && ! (is_string($value) && mb_check_encoding($value, 'UTF-8'))) {
                        $fail('The search phrase must be a UTF-8 string or an integer.');
                    }
                },
            ],
        ];
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     *
     * @throws RelationNotSearchable
     */
    public function apply(Builder $query): Builder
    {
        $like = self::byRelation($this->columns());
        $exact = self::byRelation($this->exactIntegerColumns());
        $relations = array_keys($like + $exact);

        foreach ($this->tokens() as $token) {
            $pattern = $this->pattern($token);
            $integer = $exact === [] ? null : self::integer($token);

            $query->where(function (Builder $query) use ($like, $exact, $relations, $pattern, $integer): void {
                foreach ($relations as $relation) {
                    $likeColumns = $like[$relation] ?? [];
                    $exactColumns = $integer === null ? [] : $exact[$relation] ?? [];

                    // A relation with exact columns alone and a token that is no integer: nothing can match there.
                    if ($likeColumns === [] && $exactColumns === []) {
                        continue;
                    }

                    $match = function (Builder $query) use ($likeColumns, $pattern, $exactColumns, $integer): void {
                        $this->orLike($query, $likeColumns, $pattern);
                        $this->orEqual($query, $exactColumns, $integer);
                    };

                    if ($relation === '') {
                        $match($query);

                        continue;
                    }

                    $this->orWhereRelated($query, $relation, fn (Builder $related) => $related->where($match));
                }

                // Without this, the empty group of a token no column can match would constrain nothing.
                if ($exact !== [] && $query->getQuery()->wheres === []) {
                    $query->whereRaw('0 = 1');
                }
            });
        }

        return $query;
    }

    /**
     * A relation path whose first relation lives on the model's connection
     * goes to `whereHas()`.
     *
     * One on another connection becomes `whereIn(<key>, <related query
     * selecting its key>)`, the rest of the path a `whereHas()` inside it.
     * `whereHas()` would name the related table without its database, and
     * Laravel prefixes only the outermost table of a `whereIn` subquery, so
     * every table in it is qualified here. That needs both databases on one
     * server, readable through the list's connection.
     *
     * @param  Builder<Model>  $query
     * @param  Closure(Builder<Model>): mixed  $constraint
     *
     * @throws RelationNotSearchable
     */
    private function orWhereRelated(Builder $query, string $path, Closure $constraint): void
    {
        [$name, $rest] = array_pad(explode('.', $path, 2), 2, null);
        $model = $query->getModel();
        $relation = $model->isRelation($name) ? Relation::noConstraints(fn (): mixed => $model->{$name}()) : null;

        // An unknown relation goes to whereHas() as well, which reports it.
        if (! $relation instanceof Relation || ! CrossDatabaseTables::onOtherConnection($model, $relation->getRelated())) {
            $query->orWhereHas($path, $constraint);

            return;
        }

        $connection = $model->getConnection();
        $relatedConnection = $relation->getRelated()->getConnection();
        [$key, $relatedKey] = self::keys($relation, $name, $model, (string) $connection->getName(), (string) $relatedConnection->getName());
        $related = $relation->getQuery();

        if ($rest === null) {
            $constraint($related);
        } else {
            $related->whereHas($rest, $constraint);
        }

        $subquery = $related->toBase()->select($relatedKey);
        CrossDatabaseTables::qualify($subquery, $connection->getDatabaseName());

        $query->orWhereIn($key, $subquery);
    }

    /**
     * The key of the list model and the key of the related model that match.
     *
     * Without the parent constraint, a morph relation would lose its morph
     * type, and a one-of-many relation joins a subquery that is SQL already,
     * so its tables cannot be qualified.
     *
     * @param  Relation<Model, Model, mixed>  $relation
     * @return array{string, string}
     *
     * @throws RelationNotSearchable
     */
    private static function keys(Relation $relation, string $name, Model $model, string $connection, string $relatedConnection): array
    {
        if ($relation instanceof BelongsTo && ! $relation instanceof MorphTo) {
            return [$relation->getQualifiedForeignKeyName(), $relation->getQualifiedOwnerKeyName()];
        }

        if ($relation instanceof HasOneOrMany
            && ! $relation instanceof MorphOneOrMany
            && ! ($relation instanceof SupportsPartialRelations && $relation->isOneOfMany())) {
            return [$relation->getQualifiedParentKeyName(), $relation->getQualifiedForeignKeyName()];
        }

        throw RelationNotSearchable::unsupportedOnOtherConnection($name, get_debug_type($relation), $model::class, $connection, $relatedConnection);
    }

    /**
     * The columns grouped by relation, the model's own under `''`, so a
     * relation costs one subquery per token, not one per column.
     *
     * @param  list<string>  $columns
     * @return array<string, list<string>>
     */
    private static function byRelation(array $columns): array
    {
        $grouped = [];

        foreach ($columns as $column) {
            $separator = strrpos($column, '.');

            if ($separator === false) {
                $grouped[''][] = $column;

                continue;
            }

            $grouped[substr($column, 0, $separator)][] = substr($column, $separator + 1);
        }

        return $grouped;
    }

    /**
     * The token as an integer, null unless it is ASCII digits only and within
     * PHP's integer range. Leading zeros do not count.
     */
    private static function integer(string $token): ?int
    {
        if (! ctype_digit($token)) {
            return null;
        }

        $digits = ltrim($token, '0');
        $digits = $digits === '' ? '0' : $digits;
        $integer = (int) $digits;

        // Beyond PHP_INT_MAX the cast saturates, and the digits no longer read the same.
        return (string) $integer === $digits ? $integer : null;
    }

    /**
     * The tokens of the phrase, de-duplicated case-insensitively, first
     * occurrence wins, at most {@see self::maxTokens()}.
     *
     * @return list<string>
     */
    private function tokens(): array
    {
        $unique = [];

        foreach (preg_split('/\s+/u', (string) $this->value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            $unique[mb_strtolower($token)] ??= $token;
        }

        return array_slice(array_values($unique), 0, max(0, $this->maxTokens()));
    }

    private function pattern(string $token): string
    {
        $literal = strtr($token, [
            self::ESCAPE => self::ESCAPE.self::ESCAPE,
            '%' => self::ESCAPE.'%',
            '_' => self::ESCAPE.'_',
        ]);

        return match ($this->mode()) {
            SearchMode::Prefix => $literal.'%',
            SearchMode::Contains => '%'.$literal.'%',
        };
    }

    /**
     * Laravel's `where($column, 'like', …)` has no ESCAPE clause, and the
     * default escape character differs per driver (and per `sql_mode` on
     * MySQL). A raw clause with an explicit one behaves the same everywhere.
     *
     * @param  Builder<Model>  $query
     * @param  list<string>  $columns
     */
    private function orLike(Builder $query, array $columns, string $pattern): void
    {
        $grammar = $query->getQuery()->getGrammar();

        foreach ($columns as $column) {
            $query->orWhereRaw($grammar->wrap($query->qualifyColumn($column))." like ? escape '".self::ESCAPE."'", [$pattern]);
        }
    }

    /**
     * The comparison is qualified with the table, as the LIKE is, and the
     * value bound as an integer.
     *
     * @param  Builder<Model>  $query
     * @param  list<string>  $columns
     */
    private function orEqual(Builder $query, array $columns, ?int $integer): void
    {
        foreach ($columns as $column) {
            $query->orWhere($query->qualifyColumn($column), '=', $integer);
        }
    }
}
