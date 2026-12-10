<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lava83\LaravelDdd\Domain\ReadModels\Facets\FacetReadModel;
use Lava83\LaravelDdd\Infrastructure\Http\Rules\ValidCursor;
use Lava83\LaravelDdd\Infrastructure\Models\Facets\FacetCounter;
use Lava83\LaravelDdd\Infrastructure\Models\Facets\FacetDefinition;
use Lava83\LaravelDdd\Infrastructure\Models\Filter\Builder;
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Exceptions\RelationNotSortable;
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Exceptions\SortNotApplicable;
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Sort;
use Lava83\LaravelDdd\Infrastructure\Pagination\ReadModelCursorPaginator;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Models\SortTestAccountModel;

const SORT_TEST_RELATION_FIELDS = [
    'customer_email' => 'customerUser.email',
    'personnel_number' => 'profile.personnel_number',
    'manager_name' => 'manager.name',
    'active_email' => 'activeEmailIdentifier.value',
    'latest_identifier' => 'latestIdentifier.value',
    'parent_number' => 'parent.number',
    'status_id' => 'manager.status_id',
];

/**
 * @param  list<string>  $fields
 * @param  bool  $joined  declare every relation field as joined
 */
function relationSort(array $fields, bool $joined = false): Sort
{
    return Sort::fromArray(
        $fields,
        ['number', ...array_keys(SORT_TEST_RELATION_FIELDS)],
        'id',
        relations: SORT_TEST_RELATION_FIELDS,
        joined: $joined ? array_keys(SORT_TEST_RELATION_FIELDS) : [],
    );
}

/**
 * @param  (Closure(EloquentBuilder<SortTestAccountModel>): mixed)|null  $scope
 * @return ReadModelCursorPaginator<SortTestAccountModel, stdClass>
 */
function relationSortPage(Sort $sort, int $perPage, ?string $cursor = null, ?Closure $scope = null): ReadModelCursorPaginator
{
    $query = SortTestAccountModel::query();

    if ($scope !== null) {
        $scope($query);
    }

    return ReadModelCursorPaginator::fromPage(
        $sort->paginate($query, $perPage, cursor: $cursor),
        fn (SortTestAccountModel $model): stdClass => (object) ['id' => $model->id],
    );
}

/**
 * Walk all pages forward, then back from the last one, and return the ids of
 * both walks in list order. Every cursor must pass the cursor rule.
 *
 * @return array{list<int>, list<int>}
 */
function relationSortWalk(Sort $sort, int $perPage): array
{
    $ids = fn (ReadModelCursorPaginator $page): array => array_map(fn (stdClass $item): int => $item->id, $page->items());
    $rule = fn (?Cursor $cursor): bool => $cursor === null
        || validator(['cursor' => $cursor->encode()], ['cursor' => [new ValidCursor($sort->cursorParameters(), $sort->nullableCursorParameters())]])->passes();

    $page = relationSortPage($sort, $perPage);
    $forward = [$ids($page)];

    while ($page->nextCursor() !== null && count($forward) < 20) {
        expect($rule($page->nextCursor()))->toBeTrue();
        $page = relationSortPage($sort, $perPage, $page->nextCursor()->encode());
        $forward[] = $ids($page);
    }

    $backward = [$ids($page)];

    while ($page->previousCursor() !== null && count($backward) < 20) {
        expect($rule($page->previousCursor()))->toBeTrue();
        $page = relationSortPage($sort, $perPage, $page->previousCursor()->encode());
        $backward[] = $ids($page);
    }

    return [array_merge(...$forward), array_merge(...array_reverse($backward))];
}

/*
 * The accounts on the default connection, their customer users and profiles
 * in a database attached to it, which the connection sort_customers reports
 * as its name.
 *
 * id number customer user    profile                      manager       identifiers (driver value active)  parent
 * 1  A-1    carl             P-300                        Ben           phone 0001, email x@1               -
 * 2  A-2    -                P-100                        Mia           email a@2, email b@2                A-1
 * 3  A-3    anna             P-200 (soft-deleted)         -             email c@3 inactive                  A-1
 * 4  A-4    bert (deleted)   -                            Zoe (deleted) -                                   A-2
 * 5  A-5    unknown id 9     P-050, P-400                 Ben           email d@5                           -
 * 6  A-6    anna             -                            Mia           phone 0006                          A-3
 *
 * The users and profiles tables also exist in the main database, every row
 * "decoy" and linked to every account. SQLite looks for a table without a
 * database name in main first, so a table the sort fails to qualify reads
 * the decoys.
 */
beforeEach(function (): void {
    config()->set('database.connections.sort_customers', ['driver' => 'sqlite', 'database' => 'sort_customers', 'prefix' => '']);
    DB::statement("attach database ':memory:' as sort_customers");

    foreach (['sort_test_accounts', 'sort_test_managers', 'sort_test_identifiers'] as $table) {
        Schema::dropIfExists($table);
    }

    Schema::create('sort_test_accounts', function (Blueprint $table): void {
        $table->id();
        $table->string('number');
        $table->unsignedInteger('customer_user_id')->nullable();
        $table->unsignedInteger('manager_id')->nullable();
        $table->unsignedInteger('parent_id')->nullable();
        $table->unsignedInteger('status_id');
    });
    Schema::create('sort_test_managers', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->unsignedInteger('status_id');
        $table->softDeletes();
    });
    Schema::create('sort_test_identifiers', function (Blueprint $table): void {
        $table->id();
        $table->unsignedInteger('account_id');
        $table->string('driver');
        $table->string('value');
        $table->boolean('active');
    });

    foreach (['main', 'sort_customers'] as $database) {
        Schema::create("{$database}.users", function (Blueprint $table): void {
            $table->id();
            $table->string('email');
            $table->softDeletes();
        });
        Schema::create("{$database}.profiles", function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('account_id');
            $table->string('personnel_number');
            $table->softDeletes();
        });
    }

    $deleted = '2026-01-01 00:00:00';

    DB::table('sort_test_accounts')->insert([
        ['id' => 1, 'number' => 'A-1', 'customer_user_id' => 1, 'manager_id' => 2, 'parent_id' => null, 'status_id' => 1],
        ['id' => 2, 'number' => 'A-2', 'customer_user_id' => null, 'manager_id' => 1, 'parent_id' => 1, 'status_id' => 2],
        ['id' => 3, 'number' => 'A-3', 'customer_user_id' => 2, 'manager_id' => null, 'parent_id' => 1, 'status_id' => 1],
        ['id' => 4, 'number' => 'A-4', 'customer_user_id' => 3, 'manager_id' => 3, 'parent_id' => 2, 'status_id' => 2],
        ['id' => 5, 'number' => 'A-5', 'customer_user_id' => 9, 'manager_id' => 2, 'parent_id' => null, 'status_id' => 1],
        ['id' => 6, 'number' => 'A-6', 'customer_user_id' => 2, 'manager_id' => 1, 'parent_id' => 3, 'status_id' => 1],
    ]);
    DB::table('sort_test_managers')->insert([
        ['id' => 1, 'name' => 'Mia', 'status_id' => 2, 'deleted_at' => null],
        ['id' => 2, 'name' => 'Ben', 'status_id' => 1, 'deleted_at' => null],
        ['id' => 3, 'name' => 'Zoe', 'status_id' => 1, 'deleted_at' => $deleted],
    ]);
    DB::table('sort_test_identifiers')->insert([
        ['account_id' => 1, 'driver' => 'phone', 'value' => '0001', 'active' => true],
        ['account_id' => 1, 'driver' => 'email', 'value' => 'x@1', 'active' => true],
        ['account_id' => 2, 'driver' => 'email', 'value' => 'a@2', 'active' => true],
        ['account_id' => 2, 'driver' => 'email', 'value' => 'b@2', 'active' => true],
        ['account_id' => 3, 'driver' => 'email', 'value' => 'c@3', 'active' => false],
        ['account_id' => 5, 'driver' => 'email', 'value' => 'd@5', 'active' => true],
        ['account_id' => 6, 'driver' => 'phone', 'value' => '0006', 'active' => true],
    ]);
    DB::table('sort_customers.users')->insert([
        ['id' => 1, 'email' => 'carl@customer.test', 'deleted_at' => null],
        ['id' => 2, 'email' => 'anna@customer.test', 'deleted_at' => null],
        ['id' => 3, 'email' => 'bert@customer.test', 'deleted_at' => $deleted],
    ]);
    DB::table('sort_customers.profiles')->insert([
        ['account_id' => 1, 'personnel_number' => 'P-300', 'deleted_at' => null],
        ['account_id' => 2, 'personnel_number' => 'P-100', 'deleted_at' => null],
        ['account_id' => 3, 'personnel_number' => 'P-200', 'deleted_at' => $deleted],
        ['account_id' => 5, 'personnel_number' => 'P-400', 'deleted_at' => null],
        ['account_id' => 5, 'personnel_number' => 'P-050', 'deleted_at' => null],
    ]);

    foreach (range(1, 9) as $id) {
        DB::table('main.users')->insert(['id' => $id, 'email' => 'decoy']);
        DB::table('main.profiles')->insert(['account_id' => $id, 'personnel_number' => 'decoy']);
    }
});

afterEach(function (): void {
    DB::statement('detach database sort_customers');
});

/**
 * The SQL of every query `$run` sends.
 *
 * @return list<string>
 */
function relationSortQueries(Closure $run): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    $run();

    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

describe('Sort by a relation field', function (): void {
    it('pages every row once in both directions, NULL last ascending', function (array $fields, array $order, bool $joined): void {
        foreach ([1, 2, 3, 4, 6] as $perPage) {
            [$forward, $backward] = relationSortWalk(relationSort($fields, $joined), $perPage);

            expect($forward)->toBe($order)
                ->and($backward)->toBe($order);
        }
    })->with([
        'a BelongsTo on another connection' => [['customer_email'], [3, 6, 1, 2, 4, 5]],
        'a BelongsTo on another connection, descending' => [['-customer_email'], [5, 4, 2, 1, 6, 3]],
        'a HasOne on another connection, the smallest of several' => [['personnel_number'], [5, 2, 1, 3, 4, 6]],
        'a HasOne on another connection, the smallest of several descending' => [['-personnel_number'], [6, 4, 3, 1, 2, 5]],
        'a BelongsTo on the connection' => [['manager_name'], [1, 5, 2, 6, 3, 4]],
        'a BelongsTo on the connection, descending' => [['-manager_name'], [4, 3, 6, 2, 5, 1]],
        'a constrained HasOne on the connection' => [['active_email'], [2, 5, 1, 3, 4, 6]],
        'a constrained HasOne on the connection, descending' => [['-active_email'], [6, 4, 3, 1, 5, 2]],
        'a one-of-many HasOne on the connection' => [['latest_identifier'], [6, 2, 3, 5, 1, 4]],
        'a BelongsTo to the list itself' => [['parent_number'], [2, 3, 4, 6, 1, 5]],
        'a BelongsTo to the list itself, descending' => [['-parent_number'], [5, 1, 6, 4, 3, 2]],
        'a relation field, then a column' => [['-manager_name', 'number'], [3, 4, 2, 6, 1, 5]],
        'two relation fields' => [['customer_email', '-manager_name'], [3, 6, 1, 4, 2, 5]],
        'a column, then a relation field' => [['-number', 'manager_name'], [6, 5, 4, 3, 2, 1]],
    ])->with([
        'as a subquery' => [false],
        'through a join' => [true],
    ]);

    it('reads a related table of another connection from its database', function (): void {
        DB::enableQueryLog();

        relationSortPage(relationSort(['customer_email', 'personnel_number']), 2);

        $sql = DB::getQueryLog()[0]['query'];

        expect($sql)->toContain('from "sort_customers"."users"')
            ->and($sql)->toContain('from "sort_customers"."profiles"')
            ->and($sql)->not->toContain('from "users"')
            ->and($sql)->not->toContain('from "profiles"');
    });

    it('keeps the columns of the list model and selects the relation field under its alias', function (): void {
        $models = relationSort(['status_id'])->paginate(SortTestAccountModel::query()->with('manager'), 6)->items();

        expect(array_map(fn (SortTestAccountModel $model): array => [$model->id, $model->status_id, $model->laravel_ddd_sort_status_id], $models))
            ->toBe([[1, 1, 1], [5, 1, 1], [2, 2, 2], [6, 1, 2], [3, 1, null], [4, 2, null]])
            ->and($models[0]->relationLoaded('manager'))->toBeTrue()
            ->and($models[0]->manager?->name)->toBe('Ben');
    });

    it('takes the cursor value of a relation field from its alias, not from a column of the same name', function (): void {
        // The fourth row is account 6 with status 1, its manager Mia has status 2; the fifth is account 3 with status 1 and no manager.
        expect(relationSortPage(relationSort(['status_id']), 4)->nextCursor()?->parameter('status_id'))->toBe(2)
            ->and(relationSortPage(relationSort(['status_id']), 5)->nextCursor()?->parameter('status_id'))->toBeNull();
    });

    it('selects the value alone when a global scope of the related model selects more columns', function (): void {
        $sort = Sort::fromArray(['x'], ['x'], 'id', relations: ['x' => 'scopedManager.name']);
        $models = $sort->paginate(SortTestAccountModel::query(), 6)->items();

        // Not soft-deleting, so account 4 has Zoe.
        expect(array_map(fn (SortTestAccountModel $model): int => $model->id, $models))->toBe([1, 5, 2, 6, 4, 3]);
    });

    it('compares a selected alias by its expression in the cursor constraint, as Laravel does', function (): void {
        $sort = Sort::fromArray(['-identifiers_count'], ['identifiers_count'], 'id');
        $query = fn (): EloquentBuilder => SortTestAccountModel::query()->withCount('identifiers');
        $ids = fn (CursorPaginator $page): array => array_map(fn (SortTestAccountModel $model): int => $model->id, $page->items());

        $first = $sort->paginate($query(), 2);

        DB::enableQueryLog();
        $second = $sort->paginate($query(), 2, cursor: $first->nextCursor());
        $sql = DB::getQueryLog()[0]['query'];

        expect($ids($first))->toBe([2, 1])
            ->and($ids($second))->toBe([6, 5])
            ->and($ids($sort->apply($query())->cursorPaginate(2, cursor: $first->nextCursor())))->toBe([6, 5])
            // MySQL, MariaDB and PostgreSQL take no alias in WHERE. SQLite does, so only the SQL shows the difference.
            ->and($sql)->toContain('where ((select count(*) from "sort_test_identifiers" where "sort_test_accounts"."id" = "sort_test_identifiers"."account_id") < ?')
            ->and($sql)->not->toContain('"identifiers_count" <');
    });

    it('compares a renamed column by its column in the cursor constraint', function (): void {
        $sort = Sort::fromArray(['label'], ['label'], 'id');

        DB::enableQueryLog();
        $page = $sort->paginate(
            SortTestAccountModel::query()->select('sort_test_accounts.*', 'number as label'),
            2,
            cursor: new Cursor(['label' => 'A-2', 'id' => 2]),
        );

        expect(array_map(fn (SortTestAccountModel $model): int => $model->id, $page->items()))->toBe([3, 4])
            ->and(DB::getQueryLog()[0]['query'])->toContain('("number" > ?')
            ->and(DB::getQueryLog()[0]['query'])->not->toContain('"label" >');
    });

    it('carries NULL in the cursor of a row without a related row', function (): void {
        $page = relationSortPage(relationSort(['customer_email']), 4);

        expect($page->nextCursor()?->toArray())->toBe(['customer_email' => null, 'id' => 2, '_pointsToNextItems' => true]);
    });

    it('works with a whereHas on the same relation, unqualified columns and eager loads', function (): void {
        $scope = fn (EloquentBuilder $query) => $query
            ->with('manager')
            ->where('status_id', 1)
            ->whereHas('manager', fn (EloquentBuilder $manager) => $manager->where('status_id', 1));

        $models = relationSort(['-manager_name'])->paginate(SortTestAccountModel::query()->tap($scope), 10)->items();

        expect(array_map(fn (SortTestAccountModel $model): array => [$model->id, $model->manager?->name], $models))
            ->toBe([[5, 'Ben'], [1, 'Ben']]);
    });

    it('counts the same facets with and without a relation sort', function (): void {
        $count = fn (): array => FacetCounter::count(
            fn (Builder $filter) => SortTestAccountModel::query(),
            Builder::make(),
            Builder::make(),
            FacetDefinition::column('status', 'status_id'),
        )->map(fn (FacetReadModel $facet): array => $facet->toArray())->all();

        $before = $count();
        relationSortPage(relationSort(['customer_email']), 2);

        expect($count())->toBe($before)
            ->and($before)->toBe([[['value' => 1, 'count' => 4], ['value' => 2, 'count' => 2]]]);
    });

    it('rejects a cursor of another relation field', function (): void {
        $cursor = relationSortPage(relationSort(['customer_email']), 2)->nextCursor()?->encode();
        $sort = relationSort(['manager_name']);

        expect(validator(['cursor' => $cursor], ['cursor' => [new ValidCursor($sort->cursorParameters(), $sort->nullableCursorParameters())]])->passes())->toBeFalse();
    });

    it('cannot be applied for cursorPaginate()', function (): void {
        relationSort(['manager_name'])->apply(SortTestAccountModel::query());
    })->throws(SortNotApplicable::class, 'The sort by "manager_name" may be NULL: page it with Sort::paginate()');

    it('rejects a relation that is not to-one', function (string $relation, string $type): void {
        $sort = Sort::fromArray(['x'], ['x'], 'id', relations: ['x' => $relation.'.id']);

        expect(fn () => $sort->paginate(SortTestAccountModel::query(), 2))
            ->toThrow(RelationNotSortable::class, "Sort field \"x\": relation \"{$relation}\" of ".SortTestAccountModel::class." is a {$type}. Only BelongsTo and HasOne can be sorted by.");
    })->with([
        'a HasMany' => ['identifiers', HasMany::class],
        'a BelongsToMany' => ['deputies', BelongsToMany::class],
        'a MorphTo' => ['subject', MorphTo::class],
    ]);

    it('rejects a one-of-many HasOne on another connection', function (): void {
        $sort = Sort::fromArray(['x'], ['x'], 'id', relations: ['x' => 'latestProfile.personnel_number']);

        $sort->paginate(SortTestAccountModel::query(), 2);
    })->throws(RelationNotSortable::class, 'is a one-of-many HasOne on connection "sort_customers", the list on "testing"');

    it('rejects a relation the list model does not have', function (): void {
        $sort = Sort::fromArray(['x'], ['x'], 'id', relations: ['x' => 'unknown.id']);

        $sort->paginate(SortTestAccountModel::query(), 2);
    })->throws(RelationNotSortable::class, 'Sort field "x": "unknown" is not a relation of '.SortTestAccountModel::class.'.');
});

describe('Sort by a relation field through a join', function (): void {
    /*
     * More accounts on the related rows the first six have, so ties span
     * pages, and more without a related row:
     *
     * id number customer user  profile  manager  identifiers                parent
     * 7  A-7    anna           P-100    Ben      email x@1                  A-1
     * 8  A-8    anna           -        Ben      email a@2                  A-1
     * 9  A-9    carl           P-300    Mia      email a@2, email a@2       A-1
     * 10 A-10   -              -        -        -                          -
     * 11 A-11   anna           P-100    Ben      email x@1                  A-2
     */
    beforeEach(function (): void {
        DB::table('sort_test_accounts')->insert([
            ['id' => 7, 'number' => 'A-7', 'customer_user_id' => 2, 'manager_id' => 2, 'parent_id' => 1, 'status_id' => 2],
            ['id' => 8, 'number' => 'A-8', 'customer_user_id' => 2, 'manager_id' => 2, 'parent_id' => 1, 'status_id' => 1],
            ['id' => 9, 'number' => 'A-9', 'customer_user_id' => 1, 'manager_id' => 1, 'parent_id' => 1, 'status_id' => 2],
            ['id' => 10, 'number' => 'A-10', 'customer_user_id' => null, 'manager_id' => null, 'parent_id' => null, 'status_id' => 1],
            ['id' => 11, 'number' => 'A-11', 'customer_user_id' => 2, 'manager_id' => 2, 'parent_id' => 2, 'status_id' => 1],
        ]);
        DB::table('sort_test_identifiers')->insert([
            ['account_id' => 7, 'driver' => 'email', 'value' => 'x@1', 'active' => true],
            ['account_id' => 8, 'driver' => 'email', 'value' => 'a@2', 'active' => true],
            ['account_id' => 9, 'driver' => 'email', 'value' => 'a@2', 'active' => true],
            ['account_id' => 9, 'driver' => 'email', 'value' => 'a@2', 'active' => true],
            ['account_id' => 11, 'driver' => 'email', 'value' => 'x@1', 'active' => true],
        ]);
        DB::table('sort_customers.profiles')->insert([
            ['account_id' => 7, 'personnel_number' => 'P-100', 'deleted_at' => null],
            ['account_id' => 9, 'personnel_number' => 'P-300', 'deleted_at' => null],
            ['account_id' => 11, 'personnel_number' => 'P-100', 'deleted_at' => null],
        ]);
    });

    it('pages the same rows as the subquery, with ties and rows without a value across the page borders', function (array $fields): void {
        foreach ([1, 2, 3, 4, 5, 11] as $perPage) {
            [$subquery] = relationSortWalk(relationSort($fields), $perPage);
            [$forward, $backward] = relationSortWalk(relationSort($fields, joined: true), $perPage);

            expect($subquery)->toHaveCount(11)
                ->and($forward)->toBe($subquery)
                ->and($backward)->toBe($subquery);
        }
    })->with([
        'a BelongsTo on another connection' => [['customer_email']],
        'a BelongsTo on another connection, descending' => [['-customer_email']],
        'a HasOne on another connection' => [['personnel_number']],
        'a HasOne on another connection, descending' => [['-personnel_number']],
        'a BelongsTo on the connection' => [['manager_name']],
        'a BelongsTo on the connection, descending' => [['-manager_name']],
        'a constrained HasOne on the connection' => [['active_email']],
        'a constrained HasOne on the connection, descending' => [['-active_email']],
        'a BelongsTo to the list itself' => [['parent_number']],
        'a BelongsTo to the list itself, descending' => [['-parent_number']],
        'a relation field, then a column the other way' => [['manager_name', '-number']],
        'two relation fields' => [['-customer_email', 'active_email']],
    ]);

    it('orders the rows that tie in the value by the key, across pages', function (): void {
        // anna: 3, 6, 7, 8, 11; carl: 1, 9; without a visible customer user: 2, 4, 5, 10.
        expect(relationSortWalk(relationSort(['customer_email'], joined: true), 2)[0])->toBe([3, 6, 7, 8, 11, 1, 9, 2, 4, 5, 10])
            ->and(relationSortWalk(relationSort(['-customer_email'], joined: true), 2)[0])->toBe([10, 5, 4, 2, 9, 1, 11, 8, 7, 6, 3]);
    });

    it('joins a list row once to the smallest of several related rows, also when two hold that value', function (): void {
        $models = relationSort(['active_email'], joined: true)->paginate(SortTestAccountModel::query(), 20)->items();

        // Account 2 has a@2 and b@2, account 9 has a@2 twice.
        expect(array_map(fn (SortTestAccountModel $model): array => [$model->id, $model->laravel_ddd_sort_active_email], $models))->toBe([
            [2, 'a@2'], [8, 'a@2'], [9, 'a@2'], [5, 'd@5'], [1, 'x@1'], [7, 'x@1'], [11, 'x@1'],
            [3, null], [4, null], [6, null], [10, null],
        ]);
    });

    it('sorts a related row without a value as a missing one', function (): void {
        Schema::drop('sort_test_managers');
        Schema::create('sort_test_managers', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedInteger('status_id');
            $table->softDeletes();
        });
        DB::table('sort_test_managers')->insert([
            ['id' => 1, 'name' => null, 'status_id' => 2, 'deleted_at' => null],
            ['id' => 2, 'name' => 'Ben', 'status_id' => 1, 'deleted_at' => null],
        ]);

        foreach ([false, true] as $joined) {
            expect(relationSortWalk(relationSort(['manager_name'], $joined), 3)[0])->toBe([1, 5, 7, 8, 11, 2, 3, 4, 6, 9, 10]);
        }
    });

    it('moves from the values into the rows without one and back', function (): void {
        $sort = relationSort(['manager_name'], joined: true);
        // Ben: 1, 5, 7, 8, 11; Mia: 2, 6, 9; without a visible manager: 3, 4, 10.
        $second = relationSortPage($sort, 7, relationSortPage($sort, 7)->nextCursor()?->encode());
        $first = relationSortPage($sort, 7, $second->previousCursor()?->encode());
        $ids = fn (ReadModelCursorPaginator $page): array => array_map(fn (stdClass $item): int => $item->id, $page->items());

        expect($ids($second))->toBe([9, 3, 4, 10])
            ->and($second->previousCursor()?->parameter('manager_name'))->toBe('Mia')
            ->and($ids($first))->toBe([1, 5, 7, 8, 11, 2, 6])
            ->and($ids(relationSortPage($sort, 2, (new Cursor(['manager_name' => null, 'id' => 4], false))->encode())))->toBe([9, 3]);
    });

    it('takes the cursor of the subquery, and the subquery the cursor of the join', function (): void {
        $joined = relationSort(['-customer_email'], joined: true);
        $subquery = $joined->withoutJoin();
        $ids = fn (ReadModelCursorPaginator $page): array => array_map(fn (stdClass $item): int => $item->id, $page->items());

        $cursorOfJoin = relationSortPage($joined, 5)->nextCursor();
        $cursorOfSubquery = relationSortPage($subquery, 5)->nextCursor();

        expect($cursorOfJoin?->toArray())->toBe($cursorOfSubquery?->toArray())
            ->and($ids(relationSortPage($subquery, 5, $cursorOfJoin?->encode())))->toBe([1, 11, 8, 7, 6])
            ->and($ids(relationSortPage($joined, 5, $cursorOfSubquery?->encode())))->toBe([1, 11, 8, 7, 6]);
    });

    it('reads the related table first, orders by its column alone and keeps the list columns unambiguous', function (): void {
        $queries = relationSortQueries(fn () => relationSortPage(relationSort(['manager_name'], joined: true), 2));
        $values = '(select "sort_test_managers"."id" as "laravel_ddd_sort_join_key", "sort_test_managers"."name" as "laravel_ddd_sort_join_value" from "sort_test_managers"'
            .' where "sort_test_managers"."deleted_at" is null and "sort_test_managers"."name" is not null) as "laravel_ddd_sort_join"';
        $join = 'from '.$values.' inner join "sort_test_accounts" on "laravel_ddd_sort_join"."laravel_ddd_sort_join_key" = "sort_test_accounts"."manager_id"';

        expect($queries)->toBe([
            // The boundary: the value of the third row, by the index of the related table alone.
            'select "laravel_ddd_sort_join"."laravel_ddd_sort_join_value" '.$join
                .' order by "laravel_ddd_sort_join"."laravel_ddd_sort_join_value" asc limit 1 offset 2',
            // The rows before the boundary value: none, as the first three rows share it.
            'select "sort_test_accounts".*, "laravel_ddd_sort_join"."laravel_ddd_sort_join_value" as "laravel_ddd_sort_manager_name" '.$join
                .' where "laravel_ddd_sort_join"."laravel_ddd_sort_join_value" < ?'
                .' order by "laravel_ddd_sort_join"."laravel_ddd_sort_join_value" asc, "id" asc limit 3',
            // The rows of the boundary value, by the key.
            'select "sort_test_accounts".*, "laravel_ddd_sort_join"."laravel_ddd_sort_join_value" as "laravel_ddd_sort_manager_name" '.$join
                .' where "laravel_ddd_sort_join"."laravel_ddd_sort_join_value" = ? order by "id" asc limit 3',
        ]);
    });

    it('reads the rows without a value through a left join, in the order of the key', function (): void {
        $queries = relationSortQueries(fn () => relationSortPage(relationSort(['-manager_name'], joined: true), 2));

        expect($queries)->toBe([
            'select "sort_test_accounts".*, "laravel_ddd_sort_join"."laravel_ddd_sort_join_value" as "laravel_ddd_sort_manager_name" from "sort_test_accounts"'
                .' left join (select "sort_test_managers"."id" as "laravel_ddd_sort_join_key", "sort_test_managers"."name" as "laravel_ddd_sort_join_value" from "sort_test_managers"'
                .' where "sort_test_managers"."deleted_at" is null and "sort_test_managers"."name" is not null) as "laravel_ddd_sort_join"'
                .' on "laravel_ddd_sort_join"."laravel_ddd_sort_join_key" = "sort_test_accounts"."manager_id"'
                .' where "laravel_ddd_sort_join"."laravel_ddd_sort_join_key" is null order by "id" desc limit 3',
        ]);
    });

    it('joins with STRAIGHT_JOIN on MySQL and MariaDB, so the related table is read first', function (string $driver): void {
        config()->set('database.connections.sort_straight', ['driver' => $driver, 'database' => 'sort', 'host' => '127.0.0.1', 'username' => 'sort', 'password' => '', 'prefix' => '']);

        $queries = DB::connection('sort_straight')->pretend(
            fn () => relationSort(['manager_name'], joined: true)->paginate(SortTestAccountModel::on('sort_straight'), 2),
        );

        expect($queries[0]['query'])->toBe(
            'select `laravel_ddd_sort_join`.`laravel_ddd_sort_join_value` from (select `sort_test_managers`.`id` as `laravel_ddd_sort_join_key`, `sort_test_managers`.`name` as `laravel_ddd_sort_join_value`'
            .' from `sort_test_managers` where `sort_test_managers`.`deleted_at` is null and `sort_test_managers`.`name` is not null) as `laravel_ddd_sort_join`'
            .' straight_join `sort_test_accounts` on `laravel_ddd_sort_join`.`laravel_ddd_sort_join_key` = `sort_test_accounts`.`manager_id`'
            .' order by `laravel_ddd_sort_join`.`laravel_ddd_sort_join_value` asc limit 1 offset 2',
        );
    })->with(['mysql', 'mariadb']);

    it('reads a related table of another connection from its database, in every query', function (array $fields): void {
        $sort = relationSort($fields, joined: true);
        $queries = relationSortQueries(function () use ($sort): void {
            relationSortWalk($sort, 3);
            relationSortPage($sort->withoutJoin(), 20);
        });

        // Four pages forward and three back, each of them several queries.
        expect(count($queries))->toBeGreaterThan(14);

        foreach ($queries as $sql) {
            expect($sql)->toContain('from "sort_customers".')
                ->not->toContain('from "users"')
                ->not->toContain('from "profiles"');
        }
    })->with([
        'a BelongsTo' => [['customer_email']],
        'a HasOne' => [['personnel_number']],
        'a HasOne, descending' => [['-personnel_number']],
    ]);

    it('keeps the columns of the list model and selects the value under its alias', function (): void {
        $models = relationSort(['status_id'], joined: true)->paginate(SortTestAccountModel::query(), 4)->items();

        // Each manager has an id and a status_id of its own.
        expect(array_map(fn (SortTestAccountModel $model): array => [$model->id, $model->status_id, $model->laravel_ddd_sort_status_id], $models))
            ->toBe([[1, 1, 1], [5, 1, 1], [7, 2, 1], [8, 1, 1]])
            ->and(array_keys($models[0]->getAttributes()))->toBe(['id', 'number', 'customer_user_id', 'manager_id', 'parent_id', 'status_id', 'laravel_ddd_sort_status_id']);
    });

    it('applies a filter with an unqualified column the related table has too to the list', function (): void {
        $scope = fn (EloquentBuilder $query) => $query->where('status_id', 1)->where('id', '>', 1)->whereHas('manager', fn (EloquentBuilder $manager) => $manager->where('status_id', 1));
        $ids = fn (Sort $sort): array => array_map(
            fn (SortTestAccountModel $model): int => $model->id,
            $sort->paginate(SortTestAccountModel::query()->tap($scope), 20)->items(),
        );

        // Ben has status 1 and manages 1, 5, 7, 8 and 11; account 1 fails the id, account 7 the status.
        expect($ids(relationSort(['-manager_name'], joined: true)))->toBe([11, 8, 5])
            ->and($ids(relationSort(['-manager_name'])))->toBe([11, 8, 5]);
    });

    it('applies the global scopes of the list model in every query', function (): void {
        SortTestAccountModel::addGlobalScope('open', fn (EloquentBuilder $query) => $query->where('status_id', 1));

        try {
            [$forward, $backward] = relationSortWalk(relationSort(['manager_name'], joined: true), 2);
        } finally {
            SortTestAccountModel::clearBootedModels();
        }

        expect($forward)->toBe([1, 5, 8, 11, 6, 3, 10])
            ->and($backward)->toBe($forward);
    });

    it('loads the relations of the page once, and leaves the query as it was', function (): void {
        $query = SortTestAccountModel::query()->with('manager')->orderBy('number');
        $sql = $query->toSql();
        $models = [];

        $queries = relationSortQueries(function () use ($query, &$models): void {
            $models = relationSort(['customer_email'], joined: true)->paginate($query, 8)->items();
        });

        // Six accounts with a customer user, two without: the values and the rows without one.
        expect(array_map(fn (SortTestAccountModel $model): array => [$model->id, $model->manager?->name], $models))
            ->toBe([[3, null], [6, 'Mia'], [7, 'Ben'], [8, 'Ben'], [11, 'Ben'], [1, 'Ben'], [9, 'Mia'], [2, 'Mia']])
            ->and(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select * from "sort_test_managers"')))->toHaveCount(1)
            ->and($query->toSql())->toBe($sql);
    });

    it('fills the page from the next values when rows vanish between the queries', function (): void {
        $deleted = false;

        // After the boundary is found, the rows before it and one row at it are gone.
        DB::listen(function ($query) use (&$deleted): void {
            if (! $deleted && str_contains($query->sql, 'limit 1 offset')) {
                $deleted = true;
                DB::table('sort_test_accounts')->whereIn('id', [3, 6, 7, 8, 1])->delete();
            }
        });

        // anna: 3, 6, 7, 8, 11; carl: 1, 9. The boundary of six rows is carl.
        $page = relationSortPage(relationSort(['customer_email'], joined: true), 5);

        expect(array_map(fn (stdClass $item): int => $item->id, $page->items()))->toBe([11, 9, 2, 4, 5]);
    });

    it('sorts by the subquery where the join cannot serve', function (array $fields, array $order): void {
        $queries = relationSortQueries(function () use ($fields, $order): void {
            expect(relationSortWalk(relationSort($fields, joined: true), 11)[0])->toBe($order);
        });

        // One query forward, one back from the only page.
        expect($queries)->toHaveCount(1)
            ->and($queries[0])->not->toContain('laravel_ddd_sort_join');
    })->with([
        'a one-of-many HasOne' => [['latest_identifier'], [6, 8, 9, 2, 3, 5, 1, 7, 11, 4, 10]],
        'a joined field that is not the first of the order' => [['-number', 'manager_name'], [9, 8, 7, 6, 5, 4, 3, 2, 11, 10, 1]],
    ]);

    it('sorts by the subquery after withoutJoin()', function (): void {
        $queries = relationSortQueries(fn () => relationSortPage(relationSort(['manager_name'], joined: true)->withoutJoin(), 3));

        expect($queries)->toHaveCount(1)
            ->and($queries[0])->toContain('(select min("sort_test_managers"."name") from "sort_test_managers"')
            ->and($queries[0])->not->toContain('laravel_ddd_sort_join');
    });

    it('rejects a joined relation that is not to-one', function (): void {
        $sort = Sort::fromArray(['x'], ['x'], 'id', relations: ['x' => 'identifiers.id'], joined: ['x']);

        $sort->paginate(SortTestAccountModel::query(), 2);
    })->throws(RelationNotSortable::class, 'relation "identifiers" of '.SortTestAccountModel::class.' is a '.HasMany::class);
});
