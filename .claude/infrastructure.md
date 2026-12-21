# Infrastructure layer — `src/Infrastructure/**`

Eloquent implementations of domain contracts: Models, Mappers, Repositories, and the event publisher.

Deptrac: `Infrastructure → Domain, Application, InfraModel, AllowedPrimitives`.

## Model

`Infrastructure\Models\Model` extends Eloquent and provides:

- `Filterable` (`indexzer0/eloquent-filtering`) with an `allowedFilters(): ?AllowedFilterList` hook that returns `null` by default
- `getFillable()` merging `['id', 'version', 'created_at', 'updated_at']` into the subclass `$fillable`
- `casts()` for `created_at`/`updated_at` (`datetime`) and `version` (`integer`)
- `toEntity(): Entity` and `entityMapper(): EntityMapper`, both resolving through `$entityClassName`

It does **not** provide UUID keys. Those are opt-in via the `Concerns\HasUuids` trait, which wraps Eloquent's `HasUuids` and generates UUIDv7.

```php
<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use App\Domain\Blog\Article;
use Lava83\LaravelDdd\Infrastructure\Models\Concerns\HasUuids;
use Lava83\LaravelDdd\Infrastructure\Models\Model;

/**
 * @property string $id
 * @property string $title
 */
final class ArticleModel extends Model
{
    use HasUuids;

    protected $table = 'articles';

    /** @var class-string<Article> */
    protected ?string $entityClassName = Article::class;

    /** @var list<string> */
    protected $fillable = ['title'];
}
```

Forgetting `$entityClassName` throws `Models\Exceptions\EntityClassNotAvailable` on the first `toEntity()` / `entityMapper()` call, not at boot.

`toEntity()` is declared `: Entity`, not `: Aggregate`. Passing its result straight into `Repository::deleteEntity(Aggregate $aggregate)` fails PHPStan level 6 — narrow with a `@var` annotation or go through a typed read method.

Migrations must add `id`, `version` and timestamps themselves — the base model manages them but does not create them:

```php
Schema::create('articles', function (Blueprint $table): void {
    $table->uuid('id')->primary();
    $table->string('title');
    $table->unsignedInteger('version')->default(1);
    $table->timestamps();
});
```

## Mapper

The single translation point between domain and database. Extend `Mappers\EntityMapper` and implement `Contracts\EntityMapper`.

Note the signature: `toEntity()` takes `Illuminate\Database\Eloquent\Model`, **not** the package `Model`. Annotate both `@extends` and `@implements` or the generics don't propagate.

```php
<?php

declare(strict_types=1);

namespace App\Infrastructure\Mappers;

use App\Domain\Blog\Article;
use App\Infrastructure\Models\ArticleModel;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Lava83\LaravelDdd\Domain\Entities\Entity;
use Lava83\LaravelDdd\Infrastructure\Contracts\EntityMapper;
use Lava83\LaravelDdd\Infrastructure\Mappers\EntityMapper as BaseMapper;

/**
 * @extends BaseMapper<Article, ArticleModel>
 *
 * @implements EntityMapper<Article, ArticleModel>
 */
final class ArticleMapper extends BaseMapper implements EntityMapper
{
    /**
     * @param  ArticleModel  $model
     */
    public static function toEntity(EloquentModel $model, bool $deep = false): Article
    {
        /** @var ArticleModel $model */
        $article = Article::fromState($model);

        $article->hydrate($model); // restores version and timestamps

        return $article;
    }

    /**
     * @param  Article  $entity
     */
    public static function toModel(Entity $entity): ArticleModel
    {
        return self::findOrCreateModelFillData($entity, ArticleModel::class, [
            'title' => (string) $entity->title(),
        ]);
    }
}
```

Base helpers, both `protected static`:

- `findOrCreateModel(Entity $entity, string $modelClass)` — `findOr()` on the primary key, falling back to a fresh instance from the container. The fallback is only for a new entity. One that `isPersisted()` (hydrated from a stored row) must find its row again: the lookup ignores the soft-delete scope and throws `Domain\Exceptions\EntityNotFound` when the row is gone and `Exceptions\ModelWasDeleted` when it is soft-deleted. Without this, a row deleted after loading came back as a fresh model and `saveEntity()` inserted a copy (#55). A mapper that never calls `hydrate()` leaves its entities new and keeps the old fallback.
- `findOrCreateModelFillData(Entity $entity, string $modelClass, array $data)` — the above, plus `fill()` with `id`, `version`, `created_at`, `updated_at` merged in front of `$data`.

The base class has no `toEntity()` — hydration direction is entirely yours, including calling `Entity::hydrate()` and handling `$deep`.

Rough edge: `findOrCreateModel()` passes the `Id` **object** into `findOr()` rather than `->value()`. It works via PDO string coercion. Don't copy the pattern into new code.

## Mapper registration

`EntityMapperResolver` is bound as a singleton to `EntityMapperResolverContract` in `LaravelDddServiceProvider`. Consumers register mappers in a provider's `boot()`:

```php
entity_mapper_resolver()->registerMapper(Article::class, new ArticleMapper());
```

An unregistered entity class throws `Mappers\Exceptions\NoMapperFoundForEntity` on resolve. The resolver is keyed by entity class, so `Collection<class-string<Entity>, EntityMapper>` — key type always spelled out.

## Repository

`Infrastructure\Repositories\Repository` is `@template TModel of Model, TAggregate of Aggregate<TModel, *>`. Set `$entityClassName` — the base reads exactly that property name — or `entityMapper()` throws `Repositories\Exceptions\EntityClassNotAvailable`.

The base gives you protected building blocks; the public read/write surface is yours:

- `saveEntity(Aggregate): Model` — maps to a model, persists **only if the aggregate is dirty or the row is new**, re-hydrates the aggregate, then runs the `syncDependencies()` hook, and finally dispatches the aggregate's uncommitted events
- `syncDependencies(Aggregate, Model)` — **no-op extension hook** run inside `saveEntity()` after the row is persisted and *before* events dispatch; override it to persist dependent rows (child records, pivot rows) that belong to the same write. See the Rules below.
- A repository that implements `Contracts\AuditedRepository` runs `saveEntity()`, `deleteEntity()` and `deleteRelatedEntity()` in a transaction of its own and writes audit rows in it; see "Audit log" below. Without the interface the three behave as before (no transaction, same queries).
- `deleteEntity(Aggregate)`, `deleteEntities(Collection)`, `deleteRelatedEntity(Aggregate, string $relation, int|string $relatedId)`
- Saving or deleting an aggregate whose row was deleted after it was loaded throws `EntityNotFound` (row gone) or `ModelWasDeleted` (row soft-deleted) from `makeModel()`, before anything is written or dispatched, even for a clean aggregate. Restoring a trashed row is the caller's explicit decision, never a side effect of `save()`.
- `updateWithVersionGuard(Aggregate, Model)`, `dispatchUncommittedEvents(Aggregate)`, `syncEntityFromModel(Aggregate, Model)`, `makeModel(Aggregate): Model`
- `entityMapper(): EntityMapper`

```php
<?php

declare(strict_types=1);

namespace App\Infrastructure\Repositories;

/**
 * @extends Repository<ArticleModel, Article>
 */
final class EloquentArticleRepository extends Repository implements ArticleRepository
{
    /** @var class-string<Article> */
    protected ?string $entityClassName = Article::class;

    public function nextId(): ArticleId
    {
        return ArticleId::generate();
    }

    public function save(Article $article): void
    {
        DB::transaction(fn () => $this->saveEntity($article));
    }

    public function find(ArticleId $id): ?Article
    {
        /** @var Article|null */
        return ArticleModel::query()->find($id->value())?->toEntity();
    }

    public function delete(Uuid $id): void
    {
        $article = $this->find(ArticleId::fromString($id->value()));

        if ($article !== null) {
            $this->deleteEntity($article);
        }
    }
}
```

Rules:

- Wrap every write in `DB::transaction()`. The base class does not open one — and event dispatch is now deferred to that transaction's commit (see Domain events), so the wrapper is what buys correct ordering and rollback safety, not just atomicity.
- Sync dependent rows (child records, pivot rows) by **overriding `syncDependencies(Aggregate, Model)`**, not after `saveEntity()` returns. The hook runs inside `saveEntity()` after the aggregate's own row is persisted and before its events dispatch, so relations are in place before any listener sees the event. The `$model` argument is the just-persisted row — associate related records to it.
- **Trap — the aggregate in memory after a rollback.** `persistDirtyEntity()` hydrates the aggregate right after its own row is written. An exception after that point (in `syncDependencies()`, or in an audited repository while the audit rows are written) rolls the rows back, but the aggregate stays clean, persisted and at the new version. Reload it before retrying: saving it again skips the write (clean), fails the version guard (dirty) or, for an aggregate that was new, throws `EntityNotFound` from `makeModel()`.
- Bind the domain contract to the Eloquent implementation in a service provider.

## Domain events

`saveEntity()` runs `syncDependencies()` and then `dispatchUncommittedEvents()`, which hands `uncommittedEvents()` to `Services\DomainEventPublisher` and marks them committed. The publisher wraps each dispatch in `DB::afterCommit()` and pushes it through Laravel's `Illuminate\Events\Dispatcher`, so domain events are ordinary Laravel events — listeners subscribe to the event class.

**Dispatch is unconditional on the save path.** `dispatchUncommittedEvents()` is called on every `saveEntity()`, independent of the persist gate; it only no-ops when the aggregate has no uncommitted events. An event recorded without a tracked property change on an existing row is therefore still published — the earlier dirty-gated "silently dropped" behaviour is gone. Record state changes through `updateAggregateRoot()` for the version bump; a bare `recordEvent()` now dispatches too.

**Dispatch is deferred to the transaction commit.** Because the publisher uses `DB::afterCommit()`, events fire only when the outermost transaction commits — after `syncDependencies()` and after every dependent write. A rollback drops them; they are never sent for work that was undone. With **no** open transaction the dispatch runs immediately (the fail-safe), so ordering and rollback-safety hold only when the write is wrapped in `DB::transaction()`. Listeners run *after* commit, i.e. outside the aggregate's transaction — do not rely on a listener writing inside that same transaction.

Events also fire from `deleteEntity()` and `deleteRelatedEntity()`, through the same after-commit publisher.

## Optimistic locking

Updates go through `updateWithVersionGuard()`. It reads the base version from `$aggregate->persistedVersion()` (the version loaded from the row, not the in-memory one), sets the model's `version` to `base + 1`, and issues a guarded write — `UPDATE ... WHERE key = ? AND version = <base>`. When no row matches (`affected !== 1`) another process advanced the row in the meantime, and it throws `Exceptions\ConcurrencyException`.

**This is real optimistic locking** and is covered by `RepositoryTest` (a stale second writer is rejected; the row is left on the first write). It is *optimistic* only: a version-guarded `UPDATE`, no `lockForUpdate()`.

Because the guard keys off `persistedVersion()`, several in-memory mutations collapse into a single stored revision: two `updateAggregateRoot()` calls take the entity to in-memory version 3, but the store still moves `1 → 2` with no false conflict, and `syncEntityFromModel()` then re-hydrates the aggregate to the stored `2`. Inserts (`$model->exists === false`) skip the guard and go through `save()`.

## API-backed repositories

`Repositories\ApiRepository` is the base for aggregates stored behind an HTTP API. Opt-in: no provider binding, no config file; the host builds `Api\ApiClient`.

- **Reads:** `fetchOne($id)` / `fetchAll($query)` call `GET {resource()}[/id]` and wrap each `data` payload through `makeRemoteModel()` in a `Models\RemoteModel`. A 404 becomes `ModelNotFoundException` naming `$modelClass`. A response without a `data` array throws `ApiException` (loud, never "no results").
- **Writes:** `persistCommands($aggregate)` — `commands()` maps `DomainEvent::class => Closure(Aggregate, DomainEvent): Response`. All uncommitted events must be mapped, else `UnmappedDomainEvent` is thrown **before the first call**. Calls run in recording order, the last response is `hydrate()`d back into the aggregate, then `dispatchUncommittedEvents()` runs. **Not atomic**: a failing call leaves earlier calls done and the events on the aggregate.
- Only `entityMapper()` and `dispatchUncommittedEvents()` of the base `Repository` are used; `saveEntity`, `makeModel` and the version guard assume a table. The API owns versioning, so there is no `ConcurrencyException` here.
- Event dispatch is not deferred to a transaction commit unless the host opens one; with no transaction it runs immediately.
- Register a mapper for the aggregate as usual (`entity_mapper_resolver()->registerMapper(...)`); `RemoteModel::toEntity()` goes through it, so set `$entityClassName` on the model.

`Api\ApiClient` is the one door to the API: `get/post/put/patch/delete`, authentication through `Api\Auth\ApiAuthenticator`, status → `Api\Exceptions\*` mapping, GET-only retries (`ApiClientConfig::$readAttempts` is the *total* number of attempts), one repeat after a 401 only for a `RefreshableAuthenticator`. `ClientCredentialsAuthenticator` caches the token as a string under a key derived from base URL and client id.

- An `ApiRepository` that implements `AuditedRepository` writes audit rows after each successful command; see "Audit log", API-backed.

Tests: `tests/Foundation/Infrastructure/{Api,Repositories/ApiRepositoryTest.php,Models/RemoteModelTest.php}`, fixtures `tests/Fixtures/Infrastructure/Api`.

## Audit log

Opt-in per repository: `Contracts\AuditedRepository` (a marker interface). Every domain event of a save is recorded with the state change of that save in an audit table, in the transaction of the aggregate (issue #78). The table is shaped so it can later serve as an outbox (one row per event, ordered per aggregate); relaying from it is not part of the package.

Pieces:

- `Audit\AggregateTypeMap` — `map(array<alias, class-string>, bool $merge = true)`, `aliases()`, `aliasFor(class-string): string`. Static methods over a container singleton (bound in `LaravelDddServiceProvider`), so the map starts empty with every application instance, unlike `Relation::morphMap()`. Exact class match; an unmapped class throws `Audit\Exceptions\AggregateTypeNotMapped` (`LogicException`).
- `Contracts\AuditContext` — `actor(): ?Audit\AuditActor` (`type()`, `id(): int|string`) and `context(): array<string, mixed>`. Bound with `bindIf()` to `Audit\NullAuditContext`, not as a singleton: actor and context are per request or job. Asked once per change set, so once per save, delete or `record()` call.
- `Audit\AuditLog` (`@internal`) opens an `Audit\AuditChangeSet` (`@internal`): alias, actor, context, a UUIDv7 change set id and the captured state change. `Audit\AuditSerializer` (`@internal`) holds the serialization rule and the redaction. `Audit\Enums\AuditOperation`: `created`, `updated`, `deleted`, `command`, `recorded`. Further cases may follow in a minor release: a `match` over it needs a default arm.
- `Audit\AuditRecorder` (public) writes rows for events without a save; see "Recorder" below.
- Config: `laravel-ddd.audit.table` (default `audit_log`; null and an empty value fall back to it, in the migration as in `AuditLog`), `laravel-ddd.audit.api_connection` (null: the default connection).
- Migration `database/migrations/create_audit_log_table.php.stub`, published through `hasMigration()` under the tag `ddd-migrations` (spatie names tags after the short package name, as `ddd-config`). It runs on the default connection; the table must exist on every connection whose models are audited, so a consumer copies the migration per further connection and sets `protected $connection`. Columns and indexes: see the stub. The indexes are named explicitly, `<prefix><table>_<aggregate|change_set_id|occurred_on>_index`: Laravel's default for the composite one is longer than the 64 characters of MySQL and MariaDB for a table name over 12 characters. The table is part of the name because PostgreSQL and SQLite want index names unique beyond the table; a name over 63 characters (PostgreSQL, which cuts silently), or one with anything but lowercase letters, digits and underscores, carries `audit_<md5 of prefix and table>` instead. Replacing characters, as Laravel's default does, would give `tenant-a_audit_log` and `tenant_a_audit_log`, or `Audit_Log` and `audit_log`, the same index names; a dot would be split by `Grammar::wrap()`. Dates are `dateTime(…, 6)`, written as `Y-m-d H:i:s.u` in the app timezone, like Eloquent writes them.

Database-backed path (`Repository`):

1. `makeModel()` runs before the transaction: the connection is known only from the model.
2. `$model->getConnection()->transaction()` (a savepoint inside the caller's transaction).
3. `AuditLog::changeSet()` resolves the alias, asks the context hook and captures the raw state change: `created` → `auditState()['state']`, `updated` → `dirty()->all()`, `deleted` → none. It serializes it once as a pre-flight check, so a missing alias or a value that cannot be stored throws before anything is written and the aggregate in memory stays untouched.
4. Write as before (`persistDirtyEntity()` when dirty or new, then `syncDependencies()`).
5. `rows()` serializes the captured state change again, now that child entities may carry the key `syncDependencies()` gave them through `idFromPersistence()` (same object references), and builds one row per uncommitted event, or one row without an event for `created`, `deleted` and a non-empty state change. `aggregate_id` and `aggregate_version` are read from the aggregate after the write, so an integer key is the assigned one. Payloads are serialized here, after the write.
6. `insert()`, then `dispatchUncommittedEvents()` as before (still after the outermost commit).

`deleteRelatedEntity()` is recorded as `updated` with the change `{<relation>: {old: <related id>, new: null}}` (decided in #78). `changes` is null for `deleted`, and for an event that changed no state.

API-backed path (`ApiRepository::persistCommands()`), when audited and there are events:

- The change set and all rows are built **before the first command** (pre-flight): a missing alias or an unstorable value throws before anything is sent. The rows carry the state of that moment; `aggregate_version` is null.
- After each successful command its row is inserted through `AuditChangeSet::attempt()`: `rescue()` around `$connection->transaction()`. The transaction makes the write a savepoint when the caller has one open, so a failing statement rolls back only the savepoint; on PostgreSQL it would otherwise abort the caller's transaction (`25P02`), and the deferred events would be lost with it. The failure is reported, the save goes on: throwing would leave the events on the aggregate, and a second save would send the commands again (decided in #78).
- After `hydrate()` of the last response, `rebind()` sets `aggregate_id` and `aggregate_version` on every row of the change set (an integer key comes from the API), again through `attempt()`.
- A failing command writes no row for itself or the commands after it; earlier rows stay, with `aggregate_version` null, unless a transaction of the caller on the audit connection rolls back.
- That transaction takes the rows with it although the calls happened: `attempt()` is only a savepoint in it. The package cannot prevent that on a shared connection. The way out is `laravel-ddd.audit.api_connection` naming a connection entry of its own; it may point at the same database, has its own session and commits independently.

Recorder (`Audit\AuditRecorder`, issue #80), for an event that belongs to an aggregate but is no save of it (a login):

- `record(class-string<Aggregate> $aggregateClass, DomainEvent $event, DomainEvent ...$further): void`; `onConnection(?string $name): self` returns a new instance (PHP allows no parameter after a variadic one), null is the default connection. It takes the `Domain\Contracts\DomainEvent` contract, as the repositories do.
- It needs the class only: alias from `AggregateTypeMap`, `#[Sensitive]` properties by reflection, identity from the event's `aggregateId()`. The aggregate is neither loaded nor saved.
- A class that does not extend `Domain\Entities\Aggregate` throws `Audit\Exceptions\NotAnAggregate`, also when it is mapped: `AggregateTypeMap` accepts any class name.
- Row: `operation` `recorded`, `aggregate_version` and `changes` null, the rest as for a save. One row per event, one change set per call.
- `AuditLog`, and with it the `AuditContext`, is resolved with `app()` on each call. Do not move it into the constructor: a recorder injected into a long-lived listener would keep the context of an earlier request or job.
- After the class check everything runs in `$connection->transaction()`, a savepoint inside the caller's transaction on that connection: resolving `AuditLog`, asking the `AuditContext`, building all rows, then one insert. The rows are rolled back with the caller, and a faulty event throws before an insert is sent. Do not move the context out of the transaction: `auth()->user()` in a login listener queries, a container binding may too, and a failing query outside the savepoint aborts the caller's transaction on PostgreSQL despite `rescue()`. A context that queries another connection is not covered.
- A failing write throws, unlike `AuditChangeSet::attempt()` of the API path, and the recorder does not call `report()`: the kernels, the queue worker and `rescue()` already do. A caller that must not fail wraps the call in `rescue()`; the savepoint keeps its transaction usable, which PostgreSQL would otherwise abort (`25P02`).
- It dispatches nothing. **Trap:** an event that an audited repository saves must not be recorded as well, or it is in the log twice.

Serialization rule (`AuditSerializer::value()`): scalars and null as they are; `Id` → `value()`; `UuidInterface` → string; `Entity` → `{id, state}` from `auditState()`, recursively and redacted; `BackedEnum` → value; `DateTimeInterface` → ATOM; any other `ValueObject` → `jsonSerialize()` (not `value()`/`toArray()`: `Email`, `Link` and `Phonenumber` return a `Stringable` from `value()`; Stefan, 21.12.2026); arrays, `Collection`, `Arrayable` and `JsonSerializable` element by element. Anything else throws `Audit\Exceptions\ValueNotAuditable` (`LogicException`), and so does a `JsonSerializable` that returns itself. JSON is encoded with `JSON_THROW_ON_ERROR`; an empty object is `{}`. The order of the arms carries the rule: the `ValueObject` arm comes before `Arrayable`, so a value object that implements `Arrayable` is still stored by `jsonSerialize()`; the `Collection` arm walks `all()` instead of `toArray()`, which would turn every `Arrayable` element, a child entity among them, into its own `toArray()`, past the rule and past redaction. Only the `UuidInterface` arm gives the same result as the later `JsonSerializable` arm.

Redaction (placeholder `AuditSerializer::REDACTED`, `[redacted]`, also for null values):

- `Domain\Attributes\Sensitive` on a property: its `old`/`new` in `changes`, in child entities too, and the payload keys `old_<property>` / `new_<property>` of the aggregate's own events (what `updateAggregateRoot($changes, EventClass)` puts there; Stefan, 21.12.2026).
- `Domain\Contracts\HasSensitiveData::sensitiveKeys()` on an event: those top-level payload keys.
- Nested payload keys are not redacted. The dispatched event is never touched: only the serialized copy is.

Traps:

- A model on another connection needs the table there; the package writes `$model->getConnection()->table(<table>)` and cannot check it.
- There is no transaction across connections. A caller's transaction encloses an audited save only on the connection of the model. On another connection the repository's own transaction is the outermost one of the model's connection: aggregate and audit rows are committed and survive the caller's rollback, and the events are dispatched right after that commit, before the caller's transaction ends (`DatabaseTransactionsManager::addCallback()` attaches to the last transaction opened, whatever its connection). A repository that is not audited opens none, so its events attach to the caller's transaction and are dropped with it, while the row stays.
- The aggregate in memory after a rollback, see the Repository rules.
- Writes that bypass the repositories (query builder, `Model::save()`) are not audited. Retention and purging are the consumer's.

Tests: `tests/Foundation/Infrastructure/Repositories/{AuditedRepositoryTest,AuditedApiRepositoryTest}.php`, `tests/Foundation/Infrastructure/Audit/**`, `tests/Foundation/LaravelDddServiceProviderTest.php` (bindings, publishing, migration). Fixtures `AuditTest*` in `tests/Fixtures/Domain/{Entities,Events}`, the repositories and mappers next to the others, `tests/Fixtures/Infrastructure/Audit/AuditLogTable` (runs the stub on a connection, reads rows with decoded JSON). The other-connection case uses a second in-memory SQLite connection, not an attached database: a prefixed connection on the shared PDO makes the schema builder create `"<prefix>.audit_log"` as one table name in `main`, and an unprefixed one writes to `main` too, so only a second database tells the connections apart. Before the release the migration and an audited save (create, update, child key, redaction, conflict, `syncDependencies()` failure, caller rollback, delete) ran against MariaDB 11.4.1 and PostgreSQL 18.7 in throwaway containers, and so did the API case of a failing audit write inside the caller's transaction; without the savepoint, PostgreSQL fails it with `25P02`. An `api_connection` entry of its own to the same database kept the API rows through the caller's rollback on both, and two audit tables migrated into one database on both, with names up to 63 characters and names that differ only in a hyphen, in case or in the schema. CI does not repeat that. The recorder's rollback with the caller, its immediate commit (seen from a second session) and the `rescue()` cases (failing insert, failing query of the `AuditContext` when it is resolved and when it is asked) ran against MariaDB 11.4.1 and PostgreSQL 18.7 the same way.

## Read queries and cursor pagination

Lists are served as read models (CQRS), not entities. Paginate the Eloquent query with `cursorPaginate()` and map the page with `Pagination\ReadModelCursorPaginator::fromPage()`:

```php
use Lava83\LaravelDdd\Infrastructure\Pagination\ReadModelCursorPaginator;

return ReadModelCursorPaginator::fromPage(
    $this->baseQuery($filter)->orderBy('account_id')->cursorPaginate($perPage),
    fn (AccountModel $m) => AccountReadModelMapper::fromAccountModel($m),
);
```

Do **not** use `->through(...)` for this. Laravel reads `next_cursor` / `prev_cursor` from the page items under the ORDER BY column name. After `through()` the items are read models, so any sort column that is not also a read model property (`account_id` vs. `id`) throws `ErrorException: Undefined property`. A SELECT alias does not help, the cursor `WHERE` clause cannot use one.

`ReadModelCursorPaginator` extends `Illuminate\Pagination\CursorPaginator` (return types and Scramble keep working) and remembers each read model's source model in a `WeakMap`, so the cursor values come from there. The domain stays free of persistence knowledge.

- Generics: `@template TModel of Model`, `@template TReadModel of object`.
- The factory is called `fromPage`, **not** `map`: a static `map()` would shadow the paginator's `__call` forwarding to the collection, and Laravel calls `$paginator->map()` itself when serialising resource collections.
- `hasMore` is copied from the source page, not derived from `hasMorePages()` (which is always `true` for a "previous" cursor and would yield a wrong `prev_cursor` on the first page).
- `fromPage()` calls `withQueryString()` and keeps the query of the source page. Query parameters therefore stay in `links`.
- Lookup is by object identity. `filter()`, `reject()` and reordering the collection keep working, and `JsonResource` wrappers are unwrapped. If you *replace* the read models (e.g. `transform()` into new objects), the item itself is used as fallback, which fails again if it lacks the sort column. Cursor values are only read from the first and last item of the page.
- No resource class is needed: `XResource::collection($page)` yields `data`, `links` and `meta` (`path`, `per_page`, `next_cursor`, `prev_cursor`). Application must not depend on this class (Deptrac: `Application` does not see `Infrastructure`).
- Ordering must be unique and stable (primary key). A cursor that does not match the ordering throws `UnexpectedValueException` (Laravel behaviour, unchanged). The cursor rule of `PaginatesByCursor` rejects such a cursor as a 422 before the query runs, see "List requests and sorting".
- `getParametersForItem()` throws `Pagination\Exceptions\CursorValueIsNull` (a `LogicException`) when an order column of the item holds NULL. Laravel would build a cursor whose `>` / `<` never matches NULL and skip or repeat rows. It extends `SortedCursorPaginator`, the page of `Sort::paginate()`, and takes its options over in `fromPage()`: a parameter in `nullableParameters` may be NULL, and one in `parameterAttributes` is read from that attribute (a relation field's alias). A plain Laravel page has neither, so nothing changes for it.

Tests: `tests/Foundation/Infrastructure/Pagination/ReadModelCursorPaginatorTest.php`, fixtures `CursorTest*`.

### Consuming a cursor page from an API

`ReadModelCursorPaginator` is the producing side (Eloquent query in). The consuming side (an API answer in, no query, no model) is `Pagination\RelayedCursorPaginator` plus `Pagination\ApiCursorPageMapper`. Both are additive and bound by nothing.

- `RelayedCursor extends Cursor` holds the token as received and returns it from `encode()`. `Cursor::encode()` rebuilds the token from decoded parameters, which is not guaranteed to give the same string back. The parameters stay empty, so `parameter()` throws; the direction comes from the position (`next()`, `previous()`). `fromEncoded()` is overridden to throw, because the inherited one would call the private constructor.
- `RelayedCursorPaginator extends CursorPaginator`. The constructor takes `(items, perPage, ?nextCursor, ?prevCursor, options, ?Cursor)`. `nextCursor()` / `previousCursor()` return the relayed tokens and derive nothing from the items. `hasMorePages()` and `onFirstPage()` are answered from the tokens (the parent derives them from the current cursor, and `hasMorePages()` is always true for a "previous" cursor). `setItems()` neither trims nor reverses. The paginator does **not** validate tokens: it knows no format.
- `ApiCursorPageMapper` knows the Laravel shape (`data`, `meta.per_page`, `meta.next_cursor`, `meta.prev_cursor`) and is strict: anything else throws `ApiException`, a token must decode via `Cursor::fromEncoded()`, a missing cursor key is an error (null and `''` are "no cursor"). `query()` builds the request query and leaves unset values out. Parameter names default to `per_page`, `cursor`, `filter` and are constructor arguments; `cursor` also names the cursor in the generated links.
- `fromResponse()` takes the application's own `$path` for the links and calls `withQueryString()`, so API URLs never leak into the response and the request query stays in the links. `links.first` / `links.last` are `null`, as for any cursor paginator.
- Why no `ApiRepository::fetchPage()`: the repository returns `RemoteModel`s for aggregates, a paginated list is read-model territory and also needed without a repository.
- Another API shape means another small mapper that feeds `RelayedCursorPaginator`; no option for foreign token formats exists on purpose.

Tests: `tests/Foundation/Infrastructure/Pagination/RelayedCursorPaginatorTest.php` and `ApiCursorPageMapperTest.php` (the latter includes a round trip through `ReadModelCursorPaginator`).

## Filter Builder

`Models\Filter\Builder` is a fluent, AND-only builder that serialises to the array shape `Model::filter()` (`indexzer0/eloquent-filtering`) consumes. It holds `Filters\Contracts\FilterDefinition` items:

- `FilterDefinition` — `identifier(): string`, `target(): ?string`, `value()`, `toArray()`. What `Builder` stores and what `merge()` compares.
- `FilterContract extends FilterDefinition` — the built-in operators (`Filters\Filter` subclasses); adds `type(): FilterType`, and `target()` is a non-null `string`. `identifier()` is `type->value`.
- `Filters\Custom` — an `eloquent-filtering` custom filter: free type string, optional target, value = scalar or (nested) array/`Collection` of scalars, validated in the constructor (`FilterValueNotValid`). `toArray()` omits `target` when null and turns Collections into arrays.

Rules:

- `Builder::custom($type, $value = true, $target = null)` rejects built-in operator names (`Exceptions\CustomFilterNotValid`). It does not consult the registry — only `fromArray()` does.
- `fromArray()` accepts an unknown type only if it is in `config('laravel-ddd.filters.custom_types')` (default `[]`); otherwise `FilterArrayNotValid::unknownType`. Custom rows treat a missing/`null` `target` as absent; built-ins still require it. No auto-derivation from `eloquent-filtering.custom_filters` — types are registered twice on purpose, so a client cannot reach filters just because some model registered them. `allowedFilters()` stays the gate at apply time.
- `merge(Override)` matches on `identifier()` + `target()` (`===`, so null equals null); `KeepExisting` is untouched.
- `without(string ...$targets)` returns a **new** Builder without every filter whose `target()` is in `$targets` (built-in and custom). Custom filters with a null target are never removed (`in_array(null, $strings, true)` is false), unknown targets are a no-op, no arguments return an equal copy. Only `merge()`, `without()` and `withoutType()` return new instances; `eq()`, `custom()` and the other operators add to the shared Collection and return `$this`, so a request filter reused for several facets must go through `without()`. Meant for client filters only — see "Facets and search".
- `withoutType(string ...$types)` returns a **new** Builder without every `Custom` filter whose `identifier()` is in `$types`, whatever its target (null included). Built-in filters are never removed, even when named by their operator (`'$eq'`); unknown types are a no-op, no arguments return an equal copy. It exists for a custom filter a client sends without a target (#66). Client filters only, like `without()`.
- Recommended use: tenant/scope predicates needing cross-table or cross-connection subqueries — implement a `FilterMethod`, register it in `eloquent-filtering.custom_filters`, allow it with `Filter::custom('$name')`, build it with `Builder::custom()`. Worked example in the README ("Custom filters").

**Upgrade note (static typing only):** `Builder::filters()` now returns `Collection<int, FilterDefinition>` instead of `Collection<int, Filter>`, and `Builder::toArray()`'s shape makes `target` optional and `value` a nested-array-capable type. Code that calls `->type()` on items from `filters()` needs a `FilterContract` check/narrowing. No runtime change for built-in filters; their serialised output is byte-identical.

Tests: `tests/Foundation/Infrastructure/Models/Filter/CustomFilterIntegrationTest.php` runs a real custom `FilterMethod` (`tests/Fixtures/Infrastructure/Filters/OwnedByFilter.php`) against the `testing` DB; `TestCase` registers `EloquentFilteringServiceProvider` for it.

## Facets and search

Free-text search and facet counts for read-model lists, on the relational database and through the same read side as the page (`baseQuery()` → `Model::filter()` → `ReadModelCursorPaginator`). No search engine on purpose: tables written outside the domain would drift from an index, and tenant scoping would have to be duplicated in it.

### Facets

- Read models: `Domain\ReadModels\Facets\FacetReadModel` / `FacetBucketReadModel`, see `.claude/domain.md`.
- `Models\Facets\FacetDefinition` — `final readonly`, private constructor. Factories `column($key, $column, $filterTarget = null, $filterType = null)` (target defaults to `$column`) and `relation($key, $relation, $column, $filterTarget = null, $filterType = null)` (target defaults to `$relation`). `$filterType` names the facet's own custom filter; a built-in operator there throws `CustomFilterNotValid::reservedType` (it is dropped by its target already and would hide the mistake). The getters are `key()`, `columnName()`, `relationName()`, `filterTarget()` and `filterType()`, because `column` and `relation` are taken by the static factories.
- `FacetDefinition::expression($key, Expression $expression, string $filterTarget, $filterType = null, array $bindings = [])` (#65): counts per value of an SQL expression over the list model. Target required. Getters `rawExpression(): ?Expression` (not `expression()`, taken by the factory) and `bindings(): list<scalar|null>`. `columnName()` keeps its `string` return type and throws `LogicException` for an expression facet, so 1.x has no type break; `FacetCounter` checks `rawExpression()` first. Chosen over a `cases()` factory (value + constraint per case): one query and little code; `cases()` would need a query per case or constraints compiled into a `CASE` with their bindings, plus an order rule for overlapping cases.
- `Models\Facets\FacetCounter::count(Closure $baseQuery, Builder $scope, Builder $requested, FacetDefinition ...$facets): Collection<int, FacetReadModel>`, in definition order. `@template TModel of Model` on `count()`, so a `Closure(Builder): Builder<UserModel>` type-checks (Eloquent's builder template is invariant).
- Per facet: `$scope->merge($requested->without($facet->filterTarget())->withoutType($facet->filterType()), KeepExisting)` (`withoutType()` only when the facet names a type) → `$baseQuery(…)` → `setEagerLoads([])`, `reorder()`, `limit`/`offset` set to null → `toBase()` (applies global scopes, soft deletes included) → group:
  - Column: `select <table.column> as facet_value, count(*) as facet_count … group by <table.column>`.
  - Relation: `Relation::noConstraints()` drops the parent constraint (BelongsToMany still joins the pivot). The related model's query gets `whereIn(<foreign key | foreign pivot key>, <list query selecting the qualified parent key>)` and `count(distinct <that key>)`, grouped by `<related table.column>`. Constraints written into the relation method (`where()`, `wherePivot()`) and the related model's global scopes stay.
  - Expression: the list query selects `(<expression>) as facet_value` (its bindings added to the `select` bindings), and an outer query on the same connection groups that derived table: `select facet_value, count(*) as facet_count from (…) as facet_values group by facet_value`. Not `GROUP BY <expression>`: its `?` placeholders would repeat, and PostgreSQL (and MySQL under `ONLY_FULL_GROUP_BY`) see two placeholders as different expressions. Grouping by the derived column also needs no alias support in `GROUP BY`.
- No `ORDER BY`: `FacetReadModel` sorts the buckets (null first), because PostgreSQL sorts NULL last.
- `Facets\Exceptions\FacetNotCountable`: unknown relation; a relation that is not HasMany/BelongsToMany (MorphToMany explicitly — without constraints it would lose its morph type); a related model on another connection (compared via `getConnection()->getName()`, since `getConnectionName()` is null for the default); a non-scalar value from the database.

**Trap — the scope rule.** The whole security property of the counter is that `$scope` is applied in full to every facet and only `$requested` is reduced. Keep the two apart from the request down to the read query:

- Merge them first and pass the result as `$requested`, and a facet on `branch_id` drops the branch scope together with the client's branch filter: counts across tenants.
- Pass the merged filter as `$scope`, and the facet's own client filter is never dropped: every tab shows the count of the selected one.
- Never call `without()` or `withoutType()` on a scope. A scope filter of the facet's own custom type stays applied.

**Trap — joins.** A column facet counts `count(*)` on the list query. A base query that joins a to-many table counts a row once per joined row. Relation facets are not affected (`count(distinct …)`); expression facets are, like column facets.

**Trap — raw SQL in an expression facet.** The expression is the one place where the counter takes raw SQL, and it goes into the query as written. It must be built in code, never from request input: whoever controls it can read any table the connection can read, through a subquery in the bucket values. Varying values go through `$bindings` (`?` placeholders); `FacetCounterTest` checks that a binding never reaches the SQL text. Clients only choose facets by key (`AcceptsFacets`, backed enum), never a definition. A keyword denylist (`;`, `--`) was deliberately not added: it would not stop a subquery and would reject legitimate string literals.

### Search

- `Models\Filter\Methods\TokenSearchFilterMethod` — abstract, `implements FilterMethod`, `use CustomFilter`. Constructor `(protected readonly string|int $value)`, named `$value` because `PendingFilter::createFilter()` passes the filter data by constructor parameter name. Subclasses implement `type()` and `columns(): list<string>`, and may override `mode(): SearchMode` (default `Prefix`) and `maxTokens(): int` (default 5). `Filter\Enums\SearchMode { Prefix, Contains }`.
- `exactIntegerColumns(): list<string>` (default `[]`, GINI-450): columns a token matches by `=` instead of LIKE, named like `columns()` (own or `relation.column`). `integer($token)` is the gate: `ctype_digit()` (ASCII digits only, so no sign, point, exponent or other script), leading zeros dropped (`007` → 7, `000` → 0), then `(string) (int) $digits === $digits`, which fails beyond `PHP_INT_MAX` because the cast saturates. The value goes in through `orWhere(<qualified column>, '=', <int>)`, so the binding is an `int`. Why in PHP: MySQL/MariaDB compare `account_id = '12abc'` numerically and match 12. Both kinds of columns are grouped by relation path (`byRelation()`) and share one subquery per path and token, the cross-connection `whereIn` path included; the paths are those of `columns()` first, then exact-only ones. A path with exact columns alone is skipped for a token that is no integer (an empty `whereHas()` would match every row that has the relation). With exact columns declared, a token group that ends up empty gets `0 = 1`: no column can match it. Without exact columns the SQL is the one of 1.7.0, pinned by a test.
- `format()` overrides the trait's `[]`: `value` must be present and an int or a UTF-8 string, else `MalformedFilterFormatException` instead of a `TypeError` in the constructor. `''` passes (Laravel skips non-implicit rules on empty strings) and adds no constraint.
- Tokens: `preg_split('/\s+/u', …, PREG_SPLIT_NO_EMPTY)` (Unicode whitespace, NBSP included), de-duplicated by `mb_strtolower()` with the first occurrence kept, then `array_slice(…, 0, maxTokens())`.
- SQL: one nested `where (… or …)` per token. Own columns are `orWhereRaw('<wrapped qualified column> like ? escape \'!\'')`. Relation columns are grouped by relation path (split at the last dot) into one subquery per path, with the ORs nested inside: `orWhereHas()`, or `orWhereIn()` when the first relation of the path is on another connection (below). Escaping is a single-pass `strtr` (`!` → `!!`, `%` → `!%`, `_` → `!_`).
- Relation on another connection (`orWhereRelated()`): the first relation of the path is resolved with `Relation::noConstraints()`. Not a relation, or the same connection name (`CrossDatabaseTables::onOtherConnection()`: `getConnection()->getName()`, as in `FacetCounter`, and shared with the relation sort) → `orWhereHas()` as before; an unknown relation fails there with Laravel's `BadMethodCallException`. Otherwise `keys()` takes `BelongsTo` (not `MorphTo`) → `[qualified foreign key, qualified owner key]` and `HasOne`/`HasMany` (not `MorphOne`/`MorphMany`, not one-of-many) → `[qualified parent key, qualified foreign key]`; anything else throws `Methods\Exceptions\RelationNotSearchable::unsupportedOnOtherConnection()`. The related query (`$relation->getQuery()`, so the constraints of the relation method stay) gets the rest of the path as `whereHas()`, `toBase()` applies its global scopes, `CrossDatabaseTables::qualify()` prefixes it, and the list query gets `orWhereIn(<key>, <subquery selecting the related key>)`.
- `Models\CrossDatabaseTables::qualify()` (`@internal`, shared with the relation sort) prefixes `from` and the join tables of the subquery, and of every `$where['query']` in it (`whereHas()` → `Exists`, nested wheres), with `getDatabaseName()` of their connection where it differs from the list's. A table with a dot is left alone. Why not Laravel: `Query\Builder::parseSub()` → `prependDatabaseNameIfCrossDatabaseQuery()` prefixes only the outermost `from` of a `whereIn` subquery, `whereHas()` checks no connection at all, and the grammar compiles an `exists` subquery as given. Joins matter because the existence query of a nested `BelongsToMany` joins its pivot table.
- Why the exclusions: without the parent constraint a morph relation loses its morph type, and a one-of-many `HasOne` joins a `joinSub()` that is an SQL string from the moment the relation is defined, so its table cannot be prefixed.
- Why raw: `where($column, 'like', …)` and Laravel's `whereLike()` emit no ESCAPE clause, and the implicit escape differs (`\` on MySQL unless `NO_BACKSLASH_ESCAPES`, none on SQLite).
- Register the type in `eloquent-filtering.custom_filters` only, **not** in `laravel-ddd.filters.custom_types`. The request adds it from a dedicated `search` parameter with `Builder::custom()` (`AcceptsSearch` does this), so a client cannot send it through `filters`.
- Case sensitivity is the collation's business. The `testing` connection is SQLite, which folds ASCII only: tests can prove byte-exact umlaut matching, not `Ü`/`ü` folding or `ß` = `ss`.

**Trap — search across databases.** The list's connection must read the other database as `<database>.<table>`: one server, credentials for both. That is MySQL/MariaDB. PostgreSQL cannot query across databases, and SQL Server reads `a.b` as schema and table. The package cannot check it. SQL that is a string already is out of reach of `CrossDatabaseTables::qualify()`: raw wheres, `whereIn`/`joinSub` subqueries in a global scope, a one-of-many relation deeper in the path. Its tables stay unprefixed and are looked up in the list's database.

Testing it on SQLite: `ATTACH DATABASE ':memory:' AS search_services` on `testing`, and a connection `search_services` whose `database` config is that schema name. It never connects; everything runs on `testing`, and its name is only what the prefix is built from. Every attached table needs a namesake in `main`: SQLite resolves a table without a database name in `main` first and falls back to the attached databases, so without namesakes a missing prefix goes unnoticed. `TokenSearchFilterMethodTest` fills the namesakes with `decoy` rows.

## List requests and sorting

The HTTP side of a read-model list: what turns `per_page`, `cursor`, `filters`, `sort`, `search` and `facets[]` into a page size, a `Sort`, a `Filter\Builder` and a list of facets, and the read-time errors into 422. It lives in `Infrastructure` because it uses `Filter\Builder`, Eloquent and `eloquent-filtering`; only `FacetsResource` is in `Application\Resources` (it depends on the Domain read models alone).

### Sort

- `Models\Sort\Sort` — `final readonly`, private constructor. `byKey($key)` (no fields) and `fromArray(array $fields, list<string> $allowed, string $key, list<string> $unique = [], list<string> $nullable = [], array<string, string> $relations = [])` (`'-created_at'` = descending). `$allowed` holds every field name, relation fields included; `$relations` maps a name to `relation.column`. `fields()` are the requested fields, `orders()` the applied order, `cursorParameters()` the field names of `orders()`, `nullableCursorParameters()` those that may be NULL.
- `orders()`: the fields up to the first unique one (the key, or a field in `$unique` that is not nullable), which ends the order; without one, all fields and then the key **in the direction of the last field** (ascending without fields). Both are for the index: an index on `(field)` carries the key ascending, so a backward scan gives `field DESC, key DESC`, never `field DESC, key ASC`; and MariaDB does not serve `ORDER BY email, id` from a unique index on `email` (measured in waz-api, GINI-308: filesort on every page, seconds on 1M rows). A nullable or relation field never ends it: NULL is not unique.
- `fromArray()` throws `Sort\Exceptions\SortNotValid`: `malformedField` (not a string, `''`, `'-'`), `unknownField`, `duplicateField` (also `x` with `-x`). It throws `Sort\Exceptions\RelationNotSortable::malformedPath()` (`LogicException`) for any declared path that is not `relation.column`, requested or not.
- `apply(EloquentBuilder)` calls `reorder()` and then `orderBy()` per order with the **unqualified** column, so the cursor parameters are named exactly as `cursorParameters()` says and the cursor rule can check them before the query runs. `@template TModel of Model`, returns the same builder. It throws `Sort\Exceptions\SortNotApplicable` (`LogicException`) for an order with a field that may be NULL: `cursorPaginate()` after it would compare with `>` / `<` and drop the NULL rows silently.
- `paginate(EloquentBuilder, int $perPage, string $cursorName = 'cursor', Cursor|string|null $cursor = null)` does what `paginateUsingCursor()` does, for every sort: resolves the cursor, reverses the orders (`SortField::reversed()`) for a previous cursor, orders, adds the cursor constraint, fetches `perPage + 1` and returns a `Pagination\SortedCursorPaginator` with `path`, `cursorName`, `parameters`, `nullableParameters` and `parameterAttributes` as options. For a sort without nullable fields its pages equal Laravel's (`SortPaginationTest` runs the same datasets through both). A list field that the select names as an alias (`withCount()`, `number as label`) is compared in the cursor constraint by what it stands for: `comparable()` reads `getColumns()` for `<expression> as <alias>` exactly as Laravel's `getOriginalColumnNameForCursorPagination()` (protected, so repeated here). MySQL, MariaDB and PostgreSQL reject an alias in `WHERE`; SQLite takes it, so the tests pin the SQL text. Laravel's limit applies too: the bindings of such an expression stay in the select.
- **NULL is the greatest value**, last ascending, first descending, as the issue (#72) specified, so descending mirrors ascending. Order: `case when x is null then 1 else 0 end <dir>, x <dir>`, except on `pgsql`, which sorts so natively and does not take an alias inside an expression (pinned by a `pretend()` test). MySQL, MariaDB and SQLite take the alias in the `CASE`. SQL Server takes no alias inside an `ORDER BY` expression, so a relation field fails there; not supported. The cost: MySQL/MariaDB cannot serve that order from an index on `x`.
- Cursor constraint, `whereAfter()`, recursive like Laravel's: `after(field) OR (same(field) AND after(next…))`. `after` ascending: `x > v OR x IS NULL` (the `OR` only for a nullable field), nothing after NULL (`0 = 1` in the last field, where an empty group would constrain nothing; only a cursor the rule would reject gets there); descending: `x < v`, after NULL `x IS NOT NULL`. `same`: `x = v` or `x IS NULL`. Everything goes through `whereRaw()` with the wrapped column, or the relation subquery and its bindings, so one code path serves both.
- Relation fields: `RelationSortValue::query()` (`@internal`) builds the value as Laravel's `withMin()` does: `Relation::noConstraints()`, `getRelationExistenceQuery($related->newQuery(), <parent>, min(<column>))`, `mergeConstraintsFrom($relation->getQuery())` (constraints of the relation method, removed scopes), `toBase()` (global scopes, soft deletes), orders dropped, and only the first column kept if a global scope selected more. A relation to the list's own table gets Laravel's `laravel_reserved_N` alias, and the column names it (`getRelationCountHash(false)`, as `getRelationHashedColumn()`). Only `BelongsTo` (not `MorphTo`) and `HasOne`; a one-of-many `HasOne` only on the list's connection (its join is SQL already). Others throw `RelationNotSortable::unknownRelation()` / `notToOne()` / `oneOfManyOnOtherConnection()` when sorted by. On another connection `CrossDatabaseTables::qualify()` prefixes the subquery.
- `paginate()` selects `<table>.*` if the query has no columns yet (as `withAggregate()`), then `(<subquery>) as laravel_ddd_sort_<name>` (`Sort::RELATION_ALIAS_PREFIX`), orders by the alias and repeats the subquery in the cursor constraint (an alias is not allowed in `WHERE` on MySQL). A correlated subquery, not a join: one row per list row, no ambiguous unqualified columns in filters, the model's columns untouched, `FacetCounter` unaffected.
- `Sort\SortQuery` (`@internal`) holds what `paginate()` did inline until 1.7.0: `apply($query, $orders, ?Cursor)` selects the relation subqueries (`operands()`), appends the orders and adds `whereAfter()`; `attributes($orders)` gives `parameterAttributes`. Moved out so `RelationSortJoin` orders and constrains "the other fields" with the same code. `apply()` no longer calls `reorder()`; the callers do.
- **Join form** (GINI-450), `Sort\RelationSortJoin` (`@internal`): `fromArray(..., joined: list<string>)` marks relation fields (`SortField::isJoined()`, a name that is no key of `$relations` throws `RelationNotSortable::joinedWithoutRelation()` on every build), `Sort::withoutJoin()` / `SortField::withoutJoin()` drop the mark. `paginate()` uses the join only when `orders()[0]` is joined and `RelationSortJoin::for()` returns one; it returns null for a one-of-many `HasOne` (its `joinSub` groups, nothing to drive), and resolves the relation through `RelationSortValue::relation()`, so the `unknownRelation` / `notToOne` errors are the same.
  - `values()`: `$relation->getQuery()->clone()->toBase()` (relation constraints, global scopes), orders/limit dropped, `select <related key> as laravel_ddd_sort_join_key, <column> as laravel_ddd_sort_join_value[, <pk> as laravel_ddd_sort_join_id]`, `whereNotNull(<column>)`, `CrossDatabaseTables::qualify()` on another connection. Related key: owner key for `BelongsTo`, foreign key for `HasOne`; list key: foreign key / parent key. The package-prefixed column names are what keeps unqualified list columns unambiguous. A relation to the list's own table needs no alias: the derived table is its own scope.
  - `join()`: `from` becomes an `Expression`: `(<values>) as laravel_ddd_sort_join {straight_join|inner join} <list> on <key> = <list key>`, the values' bindings put in front of the `from` bindings. `straight_join` on `mysql` / `mariadb` only. Measured on MariaDB 11.4: a plain inner join starts at the list ("Using temporary; Using filesort", 2.4 s on 1.1M rows), with `STRAIGHT_JOIN` the derived table is merged and the related index read in order (1–2 ms). `SortQuery::apply()` for the other fields runs before the swap, because `RelationSortValue` reads `from` as a string to detect a self-relation.
  - `HasOne`: `whereNotExists(select * from (<values>) as laravel_ddd_sort_join_smaller where key = <list key> and (value < joined value or (value = joined value and id < joined id)))`. Correlated on the list key, not on the joined row's key: MariaDB then evaluates it after the list's filters (first page 540 → 200 ms, narrow list 9 → 6 s in the measurement). A second derived table instead of an aliased relation query, so constraints that qualify columns with the table name keep working.
  - `rows()`: parts by the leading value. Ascending: values, then the rows without one; descending the other way round. A cursor whose leading parameter is NULL stands in the rows without a value. `present()`: `tied(cursor value, cursor)` → loop { `boundary()` = value at offset `needed - 1` ordered by the value alone; `between(after, boundary)` ordered by value and the other fields; `tied(boundary)` } until full or no boundary. The loop runs once; a second round only when rows vanish between the queries (tested with a `DB::listen` that deletes). `missing()`: `leftJoinSub` + `whereNull(key)`, ordered by the other fields. Measured: MariaDB reads the list in key order for it ("Not exists" optimisation, no hint needed) and materialises the related table for a `NOT EXISTS` (1.4 s).
  - Why steps: `ORDER BY <related value>, <list key>` filesorts the whole join (the 3.9 s trap of the ticket). Ordering by the value alone is index-served, and a range bounded on both sides holds fewer rows than a page. Equality of values is always decided by the database (collation), never in PHP: that is why the boundary is a query of its own and not the last row of a fetched page.
  - Models come from `$page->applyScopes()->getModels()`, not `get()`: eager loads (`eagerLoadRelations()`) and `applyAfterQueryCallbacks()` run once over all parts, on the caller's builder, which is never modified (every step clones it).
  - Same total order and same cursor as the subquery form, so cursors are interchangeable; `RelationSortTest` runs every dataset through both and compares the walks.
  - **No automatic choice.** The join loses on a narrow list (three rows: 0.3 s `BelongsTo`, 6 s `HasOne` vs. 2 ms), since the related index is read until enough list rows pass the filters. The consumer decides per query (`joinedRelationSortableFields()` evaluated per request, or `withoutJoin()` in the read query). A count probe before each page was considered and left out: it costs a query and re-evaluates the filters. Proposed to Stefan as a follow-up, not decided.
- `SortedCursorPaginator::getParametersForItem()` swaps `$this->parameters` for the attribute names around `parent::getParametersForItem()` and renames the result back, because Laravel's reader reads an array item's missing key unguarded. NULL passes only for `nullableParameters`, and only if a model item has the attribute at all (`getAttributes()`): a column the list query did not select reads as NULL from a model without a word, and its cursor would skip rows (`CursorValueIsNull::forMissingAttribute()`). Arrays and plain objects need no such check, Laravel's reader warns for them. It redeclares `$parameters = []`: Laravel leaves the property unset for a page built without that option. `getParametersForItem()` stays untyped like Laravel's and `ReadModelCursorPaginator`'s: a return type would break a consumer's subclass that overrides it.
- `SortField(column, SortDirection = Ascending, bool $nullable = false, ?string $relation = null, bool $joined = false)`: `isNullable()` (also true for every relation field), `relation()`, `isJoined()` (only with a relation), `reversed()`, `withoutJoin()`, `toString()` gives the request form. `Sort\Enums\SortDirection` is backed by `asc` / `desc`.

### Request blocks

Traits in `Http\Requests\Concerns`, each with `@phpstan-require-extends FormRequest`: `PaginatesByCursor`, `AcceptsFilters`, `AcceptsSort`, `AcceptsSearch`, `AcceptsFacets` (`@template TFacet of BackedEnum`). Each has a `…Rules()` method the request spreads into `rules()`; the doc comments on the rule items are for Scramble. Limits are methods (`defaultPerPage()`, `maxPerPage()`, `maxSearchLength()`), because a class cannot redefine a constant it got from a trait.

- No hooks: no trait defines `after()`, `withValidator()` or `prepareForValidation()` (the last is used by many requests in waz-api). Everything is a rule: `Http\Rules\ValidCursor`, `ValidFilters`, `DistinctSortFields`.
- `AcceptsFilters` overrides `validationData()` and decodes a JSON `filters` there, so request rules on `filters.*` (B2B: the tenant scope target) also see JSON. A non-blank string wins over an array between `getInputSource()` and `query`, because `input()` would let the body win whatever its form. The JSON is decoded twice (objects first) to tell a JSON list from a JSON object.
- `ValidFilters` runs `Builder::fromArray($rows)->toArray()`: `toArray()` is where the built-in filters check their values (`FilterValueNotValid`).
- `ValidCursor($parameters, $nullable = [])` wants exactly the expected parameters (sorted comparison) and scalar values, NULL only for a parameter in `$nullable`; `null` parameters only check that the cursor decodes. The cursor block passes `null` when the sort is invalid, so only the sort rule reports.
- Seams, detected with `method_exists()` on private, distinctly named methods: `ProvidesFilters::filters()` (used by `AcceptsFilters` and `AcceptsSearch`, PHP imports the identical trait method once) calls `clientFilterRows()` and `withSearchFilter()`; `PaginatesByCursor` calls `sortCursorParameters()` and `nullableSortCursorParameters()` of `AcceptsSort` for its `ValidCursor`. The first is unchanged since 1.3.0; a request may also define it itself. PHPStan does not analyse the traits in this package (no class in `src` uses them) and does not report errors in vendor files for consumers, so the tests are their only check.
- Blank input: Laravel skips non-implicit rules on `''`, and `ConvertEmptyStringsToNull` turns it into `null` before the rules see it over HTTP. So the parameters are `nullable` (a blank `sort=` counts as missing either way), the elements `sort.*`, `facets.*` and `filters.*` are `filled` (implicit, so a blank element fails), and `perPage()`, `sort()` and `facets()` check `filled()`. Not `required` on the elements: Scramble marks the parameter required for it. `ListRequests::resolve()` skips the middleware, so the blank cases are tested over HTTP too (`BlankListParametersTest`).
- `AcceptsSort::uniqueSortableFields()`, `nullableSortableFields()` and `relationSortableFields()` (each default `[]`) feed `$unique`, `$nullable` and `$relations` of the sort. `sort()` goes through `Sort::fromArray()` for a missing `sort` as well (no fields, so the key ascending), so a relation path that is not `relation.column` fails on every request, not only on the first sorted one. A relation field's name belongs in `sortableFields()` too, so `Rule::in()` and the OpenAPI enum list it. `joinedRelationSortableFields()` (default `[]`) feeds `$joined`; it runs per request, so it may depend on the input (`$this->filled('search') ? [] : [...]`).

### Errors and facets

- `Http\ClientFilterErrors::translate(Closure $read, string $attribute = 'filters')` turns any `FilterException` of `eloquent-filtering` (e.g. `DeniedFilterException` from `allowedFilters()`) into `ValidationException::withMessages()`; everything else passes unchanged. Reads only.
- `Application\Resources\FacetsResource` renders `Collection<int, FacetReadModel>` as `{key: [{value, count}]}`; the `@return` array shape of `toArray()` is the schema of the `FacetsResource` component. `addTo($collection, $facets, Closure $count)` returns the collection untouched for `[]` (no query), otherwise merges `meta.facets` into the existing `additional` with `array_replace_recursive()`. Scramble cannot see `meta.facets` through `addTo()` on its own, see below.

### Scramble

`dedoc/scramble` is a dev dependency and a `suggest`. `Infrastructure\Scramble\ScrambleExtensions::register()` runs from `LaravelDddServiceProvider` once the app has booted, and only if Scramble is installed and its provider loaded:

- `FacetsResourceAddToExtension` (`StaticMethodReturnTypeExtension`): types `FacetsResource::addTo()` as the collection or the collection with `additional(['meta' => ['facets' => FacetsResource]])`, so the 200 response is `anyOf` the page without and with `meta.facets`. Scramble reads a class in `vendor/` from its signature and PHPDoc only, and `@return TCollection` loses the `additional` data.
- `SortParameterSchema`, `FiltersParameterSchema` (`AllRulesSchemasTransformer`). Scramble keeps rule transformers per API, unlike the global `registerExtension()`, so `register()` adds them with `withRuleTransformers()` to every API in `getConfigurationsInstance()->all()`. That includes the APIs a consumer registers in its own `boot()`, which runs before the `booted` callback (1.4.0 added them to the default API only, and waz-api's two APIs missed them). An API registered later is cloned from the default one and has them. `RuleTransformers::all()` drops duplicate classes, so an API with them added by hand runs each once, and both transformers are idempotent anyway. Scramble drops a parameter whose `x.*` has rules, and with it its doc comment, and builds `sort[]` from `sort.*` with the enum copied onto the array. They run on `DistinctSortFields` and `ValidFilters`, the rules only `sort` and `filters` have: `sort[]` becomes an array of the `sort.*` schema (`uniqueItems`, not nullable), `filters` `anyOf` a JSON string and a list of `{type, target, value}`, with every `filters.*` rule removed, those of the request too. `value` is any value with a description: an empty schema is `{}` only until someone decodes the JSON to PHP arrays and encodes it again, then it is `[]`, which is no valid schema.

These use Scramble's internal types (0.13, pre-1.0). CI runs `composer update`, so a Scramble release that breaks them fails `ListEndpointSpecTest`. That test reads the package classes through reflection (`PackageClasses` matcher), as in a consumer; without it, Scramble analyses their code and documents something a consumer never gets.

**Traps.**

- **A request that overrides `validationData()`** must return `$this->withDecodedFilters(...)`. Otherwise its rules on `filters.*` never see JSON filters; `filters()` then throws a `LogicException` instead of handing them out.
- **The search type** goes into `eloquent-filtering.custom_filters` only, never into `laravel-ddd.filters.custom_types`. `filters()` throws a `LogicException` if it is there.
- **The key of the request and the read query must match.** With `AcceptsSort` the read query takes it from `Sort::key()`. Without it, the read query orders by its own key, and a different `listKey()` makes the cursor rule reject every cursor from page 2 on.
- **A sort column that may hold NULL must be declared** (`nullableSortableFields()`), and the read query must page with `Sort::paginate()`; an undeclared NULL throws `CursorValueIsNull`, `apply()` on a declared one `SortNotApplicable`. A datetime sort column must store whole seconds: the cursor carries the cast value as `Y-m-d H:i:s`, so fractions repeat rows ascending and skip rows descending (`SortPaginationTest` pins this).
- **A unique sort field must be unique.** The order ends at it without the key, so the next page skips every row that ties with the cursor row.

Tests: `tests/Foundation/Infrastructure/Http/**`, `tests/Foundation/Infrastructure/Models/Sort/**` (`SortPaginationTest` pages the `testing` DB), `tests/Foundation/Infrastructure/Scramble/**` (the generated document), `tests/Foundation/Application/Resources/FacetsResourceTest.php`; fixtures in `tests/Fixtures/Infrastructure/Http/Requests` (`ListRequests::resolve()` resolves a request through the container, which validates it, without the HTTP middleware), `tests/Fixtures/Infrastructure/Scramble`, `SortTestItemModel` and the `SortTest*` models of `RelationSortTest`. That test attaches `sort_customers` to `testing` with decoy `users` / `profiles` tables in main, as the cross-connection search test does, and walks every relation sort forwards and back at several page sizes. SQLite takes an alias in `WHERE`, and an attached database only stands in for a second one, so the same walks (relation sorts, nullable columns, select aliases) were also run through `Sort::paginate()` against MariaDB 11.4 and MySQL 8.0 before the release, in throwaway containers; CI does not repeat that. For the join form (GINI-450) the whole `RelationSortTest` was run against MariaDB 11.4 and MySQL 8.0 the same way (two databases `main` and `sort_customers` on one server; only the tests that pin SQLite's quoting differ), both forms were compared on PostgreSQL 18 for the relations on one connection, and the timings in the README come from a synthetic MariaDB dataset shaped like the waz-api account list (1.1M accounts, 1M users, 1.6M identifiers).

## Exceptions

| Namespace | Class |
| --- | --- |
| `Infrastructure\Exceptions` | `CantSaveModel`, `CantDeleteModel`, `CantDeleteRelatedModel`, `ConcurrencyException`, `ModelWasDeleted` |
| `Infrastructure\Audit\Exceptions` | `AggregateTypeNotMapped`, `NotAnAggregate`, `ValueNotAuditable` (all `LogicException`) |
| `Infrastructure\Mappers\Exceptions` | `NoMapperFoundForEntity` |
| `Infrastructure\Models\Exceptions` | `EntityClassNotAvailable` |
| `Infrastructure\Models\Facets\Exceptions` | `FacetNotCountable` |
| `Infrastructure\Models\Filter\Filters\Exceptions` | `FilterArrayNotValid`, `FilterValueNotValid`, `CustomFilterNotValid` |
| `Infrastructure\Models\Sort\Exceptions` | `SortNotValid`, `RelationNotSortable` and `SortNotApplicable` (both `LogicException`) |
| `Infrastructure\Pagination\Exceptions` | `CursorValueIsNull` (`LogicException`) |
| `Infrastructure\Repositories\Exceptions` | `EntityClassNotAvailable` |

The two `EntityClassNotAvailable` classes are distinct — check the namespace when catching or asserting.
