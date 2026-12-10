<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Filters;

use Lava83\LaravelDdd\Infrastructure\Models\Filter\Methods\TokenSearchFilterMethod;

/**
 * Takes its LIKE columns and its exact integer columns in the constructor, so
 * each test names what it searches. Built and applied by hand, not through
 * eloquent-filtering.
 */
final class ExactSearchFilter extends TokenSearchFilterMethod
{
    /**
     * @param  list<string>  $columns
     * @param  list<string>  $exactIntegerColumns
     */
    public function __construct(string|int $value, private readonly array $columns, private readonly array $exactIntegerColumns)
    {
        parent::__construct($value);
    }

    public static function type(): string
    {
        return '$exactSearch';
    }

    protected function columns(): array
    {
        return $this->columns;
    }

    protected function exactIntegerColumns(): array
    {
        return $this->exactIntegerColumns;
    }

    protected function maxTokens(): int
    {
        return 3;
    }
}
