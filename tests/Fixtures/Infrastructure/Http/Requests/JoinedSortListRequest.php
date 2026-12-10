<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Lava83\LaravelDdd\Infrastructure\Http\Requests\Concerns\AcceptsSort;
use Lava83\LaravelDdd\Infrastructure\Http\Requests\Concerns\PaginatesByCursor;

/**
 * A sort with two relation fields. `owner_name` pages the list through a
 * join, unless the request narrows the list with a `search`.
 */
final class JoinedSortListRequest extends FormRequest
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
            'search' => ['nullable', 'string'],
        ];
    }

    protected function listKey(): string
    {
        return 'id';
    }

    protected function sortableFields(): array
    {
        return ['rank', 'owner_name', 'team_name'];
    }

    protected function relationSortableFields(): array
    {
        return ['owner_name' => 'owner.name', 'team_name' => 'team.name'];
    }

    protected function joinedRelationSortableFields(): array
    {
        return $this->filled('search') ? [] : ['owner_name'];
    }
}
