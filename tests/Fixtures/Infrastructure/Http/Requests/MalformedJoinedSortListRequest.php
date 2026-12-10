<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Lava83\LaravelDdd\Infrastructure\Http\Requests\Concerns\AcceptsSort;
use Lava83\LaravelDdd\Infrastructure\Http\Requests\Concerns\PaginatesByCursor;

/**
 * Declares a column of the list as joined, which only a relation field can be.
 */
final class MalformedJoinedSortListRequest extends FormRequest
{
    use AcceptsSort;
    use PaginatesByCursor;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            ...$this->cursorPaginationRules(),
            ...$this->sortRules(),
        ];
    }

    protected function listKey(): string
    {
        return 'id';
    }

    protected function sortableFields(): array
    {
        return ['rank', 'owner_name'];
    }

    protected function relationSortableFields(): array
    {
        return ['owner_name' => 'owner.name'];
    }

    protected function joinedRelationSortableFields(): array
    {
        return ['rank'];
    }
}
