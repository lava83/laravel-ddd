# Laravel DDD

[![Latest Version on Packagist](https://img.shields.io/packagist/v/lava83/laravel-ddd.svg)](https://packagist.org/packages/lava83/laravel-ddd)
[![License](https://img.shields.io/packagist/l/lava83/laravel-ddd.svg)](LICENSE.md)

Foundational building blocks for Domain-Driven Design in Laravel. The package ships battle-tested base classes and contracts — Entities, Aggregates, Value Objects, Repositories, Entity ↔ Model Mappers and Domain Events — so your applications can focus on the domain instead of the plumbing.

It enforces a strict layer separation (`Domain`, `Application`, `Infrastructure`) and gives you optimistic locking, automatic domain-event dispatching on save, and a set of ready-made value objects out of the box.

## Requirements

- PHP 8.4+
- Laravel 13 (`illuminate/contracts` `^13.0`)

## Installation

```bash
composer require lava83/laravel-ddd
```

The service provider and the `LaravelDdd` facade are registered automatically through Laravel package discovery. There are no migrations to publish, and no configuration is required — you build your own domains on top of the provided base classes, as shown below. An optional config file tunes the `make:aggregate` scaffolder (see [Scaffolding](#scaffolding)).

Upgrading from an earlier major version? See [UPGRADING.md](UPGRADING.md).

## Quick start

The example models a single `Article` aggregate with a `Title` value object and persists it through a mapper and a repository. It is the smallest slice that still exercises every core building block: a value object, an aggregate, an Eloquent model, a mapper and a repository.

Suggested structure inside a consuming application:

```
app/
├── Domain/
│   └── Blog/
│       ├── Article.php
│       ├── Contracts/
│       │   └── ArticleRepository.php
│       └── ValueObjects/
│           ├── ArticleId.php
│           └── Title.php
├── Infrastructure/
│   ├── Mappers/
│   │   └── ArticleMapper.php
│   ├── Models/
│   │   └── ArticleModel.php
│   └── Repositories/
│       └── EloquentArticleRepository.php
└── Providers/
    └── BlogServiceProvider.php
```

### 1. Value objects

An identity and a small, self-validating value object. Both are immutable.

```php
<?php

declare(strict_types=1);

namespace App\Domain\Blog\ValueObjects;

use Lava83\LaravelDdd\Domain\ValueObjects\Identity\Uuid;

final class ArticleId extends Uuid {}
```

```php
<?php

declare(strict_types=1);

namespace App\Domain\Blog\ValueObjects;

use Lava83\LaravelDdd\Domain\Exceptions\ValidationException;
use Lava83\LaravelDdd\Domain\ValueObjects\ValueObject;

final class Title extends ValueObject
{
    private function __construct(private readonly string $value)
    {
        parent::__construct();
    }

    /**
     * @throws ValidationException
     */
    public static function fromString(string $value): self
    {
        return new self(trim($value));
    }

    public function value(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function jsonSerialize(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    protected function validate(): array
    {
        if ($this->value === '' || mb_strlen($this->value) > 255) {
            return ['value' => ['Title must be between 1 and 255 characters.']];
        }

        return [];
    }
}
```

Every value object implements `validate()` (error messages keyed by property name, `[]` when valid) and calls `parent::__construct()` in its constructor, which throws a `ValidationException` carrying those errors.

### 2. Aggregate

State changes go through `updateAggregateRoot()`, which tracks the change and bumps the version (and can record a domain event — see [What else is in the box](#what-else-is-in-the-box)). Business rules live here, never in the application or infrastructure layer.

```php
<?php

declare(strict_types=1);

namespace App\Domain\Blog;

use App\Domain\Blog\ValueObjects\ArticleId;
use App\Domain\Blog\ValueObjects\Title;
use Lava83\LaravelDdd\Domain\Entities\Aggregate;
use Lava83\LaravelDdd\Infrastructure\Models\Model;

final class Article extends Aggregate
{
    public function __construct(
        private readonly ArticleId $id,
        private Title $title,
    ) {
        parent::__construct();
    }

    public static function create(ArticleId $id, Title $title): self
    {
        return new self($id, $title);
    }

    public function id(): ArticleId
    {
        return $this->id;
    }

    public function title(): Title
    {
        return $this->title;
    }

    public function rename(Title $title): void
    {
        $this->updateAggregateRoot(['title' => $title]);
    }

    /**
     * Rebuild the aggregate from its persisted state.
     *
     * This is the hook the mapper calls to hydrate the aggregate. It is
     * the one place where the Domain touches an Eloquent model; the
     * `InfraModel` layer in `deptrac.yaml` permits exactly that.
     */
    public static function fromState(Model $state): static
    {
        /** @var \App\Infrastructure\Models\ArticleModel $state */
        return new self(
            ArticleId::fromString((string) $state->id),
            Title::fromString((string) $state->title),
        );
    }
}
```

### 3. Eloquent model & migration

Extend the package `Model` — it provides a UUID primary key (via the `HasUuids` concern), version tracking, timestamp casts and a filtering layer. Point the model at its entity so `toEntity()` can resolve the mapper.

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

The `id`, `version`, `created_at` and `updated_at` columns are handled by the base model, so the migration only adds them plus your own fields:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('articles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('title');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('articles');
    }
};
```

### 4. Mapper

The mapper is the single translation point between the domain and the database. `findOrCreateModelFillData()` (from the base mapper) loads or creates the row and fills the shared columns (`id`, `version`, timestamps) for you. It creates a row only for a new aggregate: one loaded from the database (`isPersisted()`, set by `hydrate()`) must find its row again. If that row was deleted after loading, saving or removing the aggregate throws `EntityNotFound`, or `ModelWasDeleted` when the row is soft-deleted, instead of inserting a copy.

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

        // Restore version and timestamps from the persisted row.
        $article->hydrate($model);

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

### 5. Repository

Keep the contract in the domain layer and the Eloquent implementation in the infrastructure layer. The base `Repository` provides `saveEntity()` / `deleteEntity()`, a version-guarded optimistic-locking check, a `syncDependencies()` hook for persisting dependent rows, and automatic domain-event dispatching; you add the read methods your application needs.

```php
<?php

declare(strict_types=1);

namespace App\Domain\Blog\Contracts;

use App\Domain\Blog\Article;
use App\Domain\Blog\ValueObjects\ArticleId;
use Lava83\LaravelDdd\Domain\Contracts\Repository;

interface ArticleRepository extends Repository
{
    public function nextId(): ArticleId;

    public function save(Article $article): void;

    public function find(ArticleId $id): ?Article;

    public function findOrFail(ArticleId $id): Article;
}
```

```php
<?php

declare(strict_types=1);

namespace App\Infrastructure\Repositories;

use App\Domain\Blog\Article;
use App\Domain\Blog\Contracts\ArticleRepository;
use App\Domain\Blog\ValueObjects\ArticleId;
use App\Infrastructure\Models\ArticleModel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lava83\LaravelDdd\Domain\ValueObjects\Identity\Uuid;
use Lava83\LaravelDdd\Infrastructure\Repositories\Repository;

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
        return ArticleModel::query()->find($id->value())?->toEntity();
    }

    public function findOrFail(ArticleId $id): Article
    {
        return ArticleModel::query()->findOrFail($id->value())->toEntity();
    }

    public function exists(Uuid $id): bool
    {
        return ArticleModel::query()->whereKey($id->value())->exists();
    }

    public function delete(Uuid $id): void
    {
        $model = ArticleModel::query()->find($id->value());

        if ($model !== null) {
            $this->deleteEntity($model->toEntity());
        }
    }

    /**
     * @return Collection<int, Article>
     */
    public function all(): Collection
    {
        return ArticleModel::query()
            ->get()
            ->map(fn (ArticleModel $model): Article => $model->toEntity());
    }

    public function count(): int
    {
        return ArticleModel::query()->count();
    }
}
```

#### Persisting dependent rows: the `syncDependencies()` hook

`saveEntity()` persists the aggregate's own row, then calls a protected `syncDependencies()` hook, and only **after** that dispatches the aggregate's domain events (which are deferred to the surrounding transaction's commit). Override the hook to persist child rows or pivot records that belong to the same write — they land *before* any event fires, and inside your `DB::transaction()`:

```php
use Lava83\LaravelDdd\Domain\Entities\Aggregate;
use Lava83\LaravelDdd\Infrastructure\Models\Model;

// in EloquentArticleRepository

/**
 * @param  Article       $aggregate
 * @param  ArticleModel  $model
 */
protected function syncDependencies(Aggregate $aggregate, Model $model): void
{
    // $model is the row that was just persisted; associate related records to
    // it here. The aggregate's domain events dispatch only after this returns.
}
```

The base implementation is an empty no-op, so repositories with no dependent rows override nothing. Because dispatch is deferred to the transaction commit, the events for the aggregate *and* everything `syncDependencies()` writes are published together once the whole `save()` commits — and dropped together if it rolls back.

### 6. Wire it up

Register the mapper with the resolver and bind the repository contract to its implementation. A dedicated service provider keeps this in one place.

```php
<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Blog\Article;
use App\Domain\Blog\Contracts\ArticleRepository;
use App\Infrastructure\Mappers\ArticleMapper;
use App\Infrastructure\Repositories\EloquentArticleRepository;
use Illuminate\Support\ServiceProvider;

final class BlogServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ArticleRepository::class, EloquentArticleRepository::class);
    }

    public function boot(): void
    {
        entity_mapper_resolver()->registerMapper(Article::class, new ArticleMapper());
    }
}
```

Register the provider in `bootstrap/providers.php`:

```php
return [
    App\Providers\AppServiceProvider::class,
    App\Providers\BlogServiceProvider::class,
];
```

### 7. Use it

```php
use App\Domain\Blog\Article;
use App\Domain\Blog\Contracts\ArticleRepository;
use App\Domain\Blog\ValueObjects\Title;

$repository = app(ArticleRepository::class);

// Create and persist a new article.
$article = Article::create($repository->nextId(), Title::fromString('Hello, DDD'));
$repository->save($article);

// Load it, change it through the domain, persist again.
$loaded = $repository->findOrFail($article->id());
$loaded->rename(Title::fromString('Hello, Domain-Driven Design'));
$repository->save($loaded); // version is bumped; optimistic locking guards concurrent writes
```

## Scaffolding

Rather than writing every class by hand (as the [Quick start](#quick-start) does), `make:aggregate` generates the building blocks for an aggregate in a bounded context: the identity value object, the aggregate root and the Eloquent model, and — optionally — a repository (contract plus Eloquent implementation) and an entity mapper.

Run it interactively and answer the prompts (aggregate name, bounded context, identity type, and whether to also create a repository and a mapper):

```bash
php artisan make:aggregate
```

Or pass everything up front:

```bash
php artisan make:aggregate Order OrderProcessing --with-repository --with-entity-mapper --id-type=uuid
```

### Options

- `name` — the aggregate name (e.g. `Order`); prompted when omitted.
- `bounded-context` — the context it lives in (e.g. `OrderProcessing`); prompted when omitted.
- `--with-repository` — also generate the repository contract and its Eloquent implementation.
- `--with-entity-mapper` — also generate the entity mapper.
- `--id-type=` — identity type, `uuid` (default) or `integer`.
- `--force` — overwrite existing files instead of skipping them.

In non-interactive contexts (e.g. CI) the prompts are skipped: arguments and options drive everything, the identity type defaults to `uuid`, and the repository and mapper are generated only when their flags are present.

### What it generates

Always:

- **`{Name}Id`** — identity value object extending the package `Uuid` or `Integer` base.
- **`{Name}`** — the aggregate root, typed `Aggregate<{Name}Model, {Name}Id>`, with `create()` / `fromState()` factory methods and a `validate()` hook.
- **`{Name}Model`** — an Eloquent model extending the package `Model`, with a `#[Table]` attribute derived from the snake-cased plural name (and the `HasUuids` concern for UUID identities).

On request:

- `--with-repository` → **`{Name}RepositoryContract`** (`findAll`, `findOrFail`, `save`, `remove`) and **`Eloquent{Name}Repository`**.
- `--with-entity-mapper` → **`{Name}Mapper`** with `toEntity()` / `toModel()`.

The generated files are skeletons: the model and mapper carry a `name` placeholder column, and the aggregate's `validate()` and the mapper's `toModel()` are left for you to complete. Existing files are reported as `SKIPPED (exists)` and left untouched unless you pass `--force`. After writing, the command prints the service-provider bindings to register — the mapper via `entity_mapper_resolver()->registerMapper(...)` and the repository via `$this->app->bind(...)` — and warns if the target root namespace isn't autoloaded yet.

### Namespaces

Two keys in `config/laravel-ddd.php` decide where the classes land:

- `bounded_contexts_root_namespace` — root namespace for generated code (default `App\BoundedContexts`).
- `bounded_contexts_without_own_layers` — whether bounded contexts share the layer namespaces (default `true`).

With the defaults, `make:aggregate Order OrderProcessing --with-repository --with-entity-mapper` writes:

```
App\BoundedContexts\Domain\OrderProcessing\Aggregates\Order
App\BoundedContexts\Domain\OrderProcessing\ValueObjects\Identity\OrderId
App\BoundedContexts\Domain\OrderProcessing\Contracts\OrderRepositoryContract
App\BoundedContexts\Infrastructure\OrderProcessing\Models\OrderModel
App\BoundedContexts\Infrastructure\OrderProcessing\Mappers\OrderMapper
App\BoundedContexts\Infrastructure\OrderProcessing\Repositories\EloquentOrderRepository
```

Set `bounded_contexts_without_own_layers` to `false` and each context owns its layers instead — the context and layer segments swap, e.g. `App\BoundedContexts\OrderProcessing\Domain\Aggregates\Order`.

Target paths are resolved from your `composer.json` PSR-4 map; if the root namespace isn't mapped yet, the command prints the `autoload` entry to add and reminds you to run `composer dump-autoload`.

Publish the config to change these defaults:

```bash
php artisan vendor:publish --tag=ddd-config
```

## What else is in the box

Beyond the slice above, the package provides an `AggregateRoot` contract with domain-event recording: events collected through `updateAggregateRoot($changes, $eventClass)` are dispatched automatically via Laravel's event system once the surrounding transaction commits — deferred with `DB::afterCommit()` — then cleared from the aggregate. With an `Integer` identity assigned on insert, events recorded before the first save (such as a `…Created` event in a `create()` factory) are moved onto the persisted key before they are dispatched. Every aggregate carries a `version` for optimistic locking and raises a `ConcurrencyException` on conflicting writes. You also get a growing catalogue of ready-made value objects — `Uuid`, `Email`, `Phonenumber`, `Money`, `Link`, `Json`, `GeoAddress` and more — plus a fluent Eloquent filtering layer on the base `Model` (see [Filtering](#filtering)), with free-text search and facet counts for read-model lists (see [Search](#search) and [Facets](#facets)), sorting (see [Sorting](#sorting)) and the request side of a list endpoint (see [List requests](#list-requests)). Repositories can opt in to an audit log of every domain event and state change, written in the aggregate's own transaction (see [Audit log](#audit-log)).

## API-backed aggregates

Aggregates that live behind an HTTP API instead of a table use `Infrastructure\Repositories\ApiRepository`. It is opt-in: the package binds nothing, so pure database users never see it.

Reading wraps the `data` payload of `GET {resource}/{id}` in a `RemoteModel` (an attribute bag that refuses `save()`, `delete()` and queries). Writing is **command-based, not diff-based**: every recorded domain event is translated to the API call that realises it. Events without a call throw `UnmappedDomainEvent` before the first request. The calls run in recording order and are **not atomic** — if one fails, the earlier ones have already happened and the events stay on the aggregate. Events are published only after the last call succeeded.

```php
final class ApiArticleRepository extends ApiRepository implements ArticleRepository
{
    protected ?string $entityClassName = Article::class;

    protected string $modelClass = ArticleModel::class; // extends RemoteModel

    public function findOrFail(ArticleId $id): Article
    {
        /** @var Article */
        return $this->fetchOne($id->value())->toEntity();
    }

    public function save(Article $article): void
    {
        $this->persistCommands($article);
    }

    protected function resource(): string
    {
        return 'v1/articles';
    }

    protected function makeRemoteModel(array $payload): RemoteModel
    {
        return ArticleModel::fromAttributes($payload);
    }

    protected function commands(): array
    {
        return [
            ArticleCreated::class => fn (Article $a): Response => $this->api->post($this->resource(), [...]),
            ArticleRenamed::class => fn (Article $a): Response => $this->api->patch(
                "{$this->resource()}/{$a->id()->value()}/title",
                ['title' => (string) $a->title()],
            ),
        ];
    }
}
```

The `ApiClient` is built by the host in its own service provider:

```php
$config = new ApiClientConfig(baseUrl: 'https://api.example.com', timeout: 30);

$this->app->singleton(ApiClient::class, fn () => new ApiClient(
    $config,
    new ClientCredentialsAuthenticator($config, clientId: '…', clientSecret: '…', tokenPath: 'v1/oauth/token'),
));
```

- Authentication is an `ApiAuthenticator` (`authorize(PendingRequest)`): `ClientCredentialsAuthenticator` (token cached as a plain string) or `StaticBearerAuthenticator`. Implement the interface for API keys or basic auth. An authenticator that also implements `RefreshableAuthenticator` gets one repeat after a 401; fixed credentials get none.
- Only GETs are retried (connection errors and 5xx, `ApiClientConfig::$readAttempts` total attempts). Writes never are — there are no idempotency keys. PUT counts as a write and is never retried either: HTTP calls it idempotent, but the client cannot know whether the API behind it applies it that way.
- Failures surface as `Infrastructure\Api\Exceptions\ApiException` subclasses (`Unauthorized`, `Forbidden`, `NotFound`, `ValidationFailed`, `Unavailable`); callers never see Laravel's `RequestException`. A 404 in `fetchOne()` becomes a `ModelNotFoundException`.
- Several APIs: build one `ApiClient` (or a thin subclass to type-hint it) per API.

## Audit log

A repository that implements `Infrastructure\Contracts\AuditedRepository` records every domain event its aggregates raise, together with the state change of the save that carries it, in an audit table. The rows are written in the same transaction as the aggregate: an audit row exists if and only if the change was committed. Repositories that do not implement the interface behave exactly as before: same queries, no transaction of their own, no audit rows.

### Setting it up

Publish the migration and run it on every connection whose models you audit (the table lives on the connection of the aggregate's model):

```bash
php artisan vendor:publish --tag=ddd-migrations
php artisan migrate
```

For a second connection, copy the published migration and set `protected $connection` in the copy. The table name is `laravel-ddd.audit.table` (default `audit_log`).

Map every audited aggregate to a stable alias, as you would with `Relation::morphMap()`. The alias goes into `aggregate_type`, so renaming a class does not orphan its rows. An audited aggregate without an alias throws `AggregateTypeNotMapped` before anything is written:

```php
use Lava83\LaravelDdd\Infrastructure\Audit\AggregateTypeMap;

// in a service provider's boot()
AggregateTypeMap::map([
    'article' => Article::class,
]);
```

Opt the repository in:

```php
use Lava83\LaravelDdd\Infrastructure\Contracts\AuditedRepository;

final class EloquentArticleRepository extends Repository implements ArticleRepository, AuditedRepository
{
    // unchanged
}
```

The Domain knows no user and no request. Bind `Infrastructure\Contracts\AuditContext` to tell the audit log who made the change and in which context; it is asked once per save or delete, and once per call of the [recorder](#recording-an-event-without-a-save). The package binds a context that returns nothing.

```php
use Lava83\LaravelDdd\Infrastructure\Audit\AuditActor;
use Lava83\LaravelDdd\Infrastructure\Contracts\AuditContext;

final class RequestAuditContext implements AuditContext
{
    public function actor(): ?AuditActor
    {
        $user = auth()->user();

        return $user === null ? null : new AuditActor('user', $user->getAuthIdentifier());
    }

    public function context(): array
    {
        return ['request_id' => request()->header('X-Request-Id'), 'source' => app()->runningInConsole() ? 'console' : 'http'];
    }
}

// in a service provider's register()
$this->app->bind(AuditContext::class, RequestAuditContext::class);
```

### What a save writes

`saveEntity()`, `deleteEntity()` and `deleteRelatedEntity()` of an audited repository open a transaction on the model's connection (a savepoint when you already have one open), capture the state change, write the aggregate, run `syncDependencies()`, write the audit rows and hand the events to the publisher, which dispatches them after the outermost commit as before. One save is one change set:

- one row per domain event of the save, each carrying the state change of the whole save;
- without an event, one row with `event_name` null, if the save created the aggregate, changed its state or deleted it; a clean save without events writes nothing.

| column | |
| --- | --- |
| `id` | UUIDv7 |
| `change_set_id` | UUIDv7, the same on every row of one save |
| `aggregate_type` | the alias from `AggregateTypeMap` |
| `aggregate_id` | the identity after the save, so an integer key the database assigned |
| `aggregate_version` | the version after the save; null for `recorded` |
| `operation` | `created`, `updated`, `deleted`, `command` for an API-backed save, or `recorded` for an [event without a save](#recording-an-event-without-a-save) |
| `event_name`, `event_version` | null without an event |
| `payload` | the event data as JSON |
| `changes` | `{"<property>": {"old": …, "new": …}}`; for `created` every property with `old` null; null for `deleted`, `recorded` and for an event that changed nothing |
| `actor_type`, `actor_id`, `context` | from the `AuditContext` |
| `occurred_on` | from the event, else the time of the save |
| `recorded_at` | the time of the write |

Deleting a related row through `deleteRelatedEntity()` is an `updated` of the aggregate with the change `{"<relation>": {"old": <related id>, "new": null}}`.

A rollback leaves no row, whether it comes from your transaction on the model's connection, an exception in `syncDependencies()` or a `ConcurrencyException`. Note that the aggregate in memory has been written to by then: after a failure past the write it is clean, persisted and carries the new version, although the row was rolled back. Load it again before you retry, as you already must after an exception in `syncDependencies()`.

There is no transaction across connections. Open yours on the connection of the aggregate's model (`DB::connection('…')->transaction(…)`); one on another connection does not enclose the audited save. The repository then commits on its own: the aggregate and its audit rows stay when your transaction rolls back, and the events are dispatched right after the repository's commit, while your transaction is still open. (Without `AuditedRepository` the row stays as well, but the events wait for your transaction and are dropped with it.)

### Serialization and redaction

Payload, changes and context are stored by one rule: scalars and null as they are; an identity as its `value()`; any other value object as its `jsonSerialize()`; a child entity as `{"id": …, "state": {…}}` (its `auditState()`, recursively); a backed enum as its value; a date in ATOM format; arrays, collections, `Arrayable` and `JsonSerializable` element by element. Anything else (a pure enum, a plain object) throws `ValueNotAuditable`: nothing is silently stored as `{}`. A state value that cannot be stored throws before the aggregate is written. A child entity that gets its key during the save (in `syncDependencies()`) is stored with that key.

Mark properties whose values must not be stored with `#[Sensitive]`. Their old and new values are stored as `[redacted]`, in child entities too, and so are the `old_<property>` / `new_<property>` keys of the payload of an event `updateAggregateRoot($changes, EventClass::class)` built from the diff:

```php
use Lava83\LaravelDdd\Domain\Attributes\Sensitive;

public function __construct(
    protected readonly AccountId $id,
    #[Sensitive]
    protected string $iban,
) {
    parent::__construct();
}
```

An event that carries a sensitive value under another key names it through `Domain\Contracts\HasSensitiveData::sensitiveKeys()`. Only top-level payload keys are redacted. The event your listeners receive keeps its full data either way.

### API-backed repositories

An `ApiRepository` that implements `AuditedRepository` writes the row of each event locally after its command returned, on the connection `laravel-ddd.audit.api_connection` (default: the default connection), with your own actor. There is no transaction around a remote call, so the row is not atomic with it:

- a failing command writes no row for itself and none for the commands after it; the rows of the commands before it stay, because those calls happened, unless a transaction you have open on the audit connection rolls back (see below);
- after the last response the rows of the save get the aggregate's identity and version from it (until then `aggregate_version` is null);
- a failing audit write is reported (`report()`) and the save goes on, in a savepoint of its own, so your open transaction survives it, on PostgreSQL too. Throwing would leave the events on the aggregate, and a second `save()` would send the commands again;
- the rows are built before the first command, so a missing alias or a value that cannot be stored throws before anything is sent.

A transaction you have open on the audit connection takes the rows with it when it rolls back, although the calls happened; an exception from a failing command does that too if it leaves your transaction. If you save API-backed aggregates inside such transactions, give the audit log a connection of its own: a second entry in `config/database.php`, which may point at the same database, named in `laravel-ddd.audit.api_connection`. It has its own session and commits independently of yours.

### Recording an event without a save

Some facts belong to an aggregate but are no save of it, such as a login. `Infrastructure\Audit\AuditRecorder` writes the audit row for such an event without loading or saving the aggregate:

```php
use Lava83\LaravelDdd\Infrastructure\Audit\AuditRecorder;

final readonly class RecordLogin
{
    public function __construct(private AuditRecorder $recorder) {}

    public function handle(Login $login): void
    {
        // A login must not fail because of the audit log, so the event is built inside rescue() too.
        rescue(fn () => $this->recorder->record(
            User::class,
            new UserLoggedIn(UserId::fromValue($login->user->getAuthIdentifier()), ['guard' => $login->guard]),
        ));
    }
}
```

The first argument is the class of the aggregate, not an alias and not a model. It must extend `Domain\Entities\Aggregate` (otherwise `NotAnAggregate`) and be in the `AggregateTypeMap` (otherwise `AggregateTypeNotMapped`). The identity comes from the event's `aggregateId()`. Further events of the same call (`record(User::class, $first, $second)`) share its change set.

The row has the operation `recorded`, and `aggregate_version` and `changes` are null. Everything else, including actor, context, serialization and redaction, is as for a save. Further operations may follow in a minor release, so give a `match` over `AuditOperation` a default arm.

- **Connection:** the default one, or the one you name: `$recorder->onConnection('audit')->record(…)`. It returns a new recorder and leaves the original as it was. The audit table must exist there.
- **Transaction:** the rows are rolled back with a transaction you have open on that connection; without one they are committed at once.
- **Failure:** a faulty event throws before any row is inserted, and a failing write throws too. The recorder does not call `report()` itself. Everything it does, asking your `AuditContext` included, runs in a savepoint of its own, so with `rescue()` around the call, as above, your open transaction goes on, on PostgreSQL too. The savepoint is on the connection of the recorder: a query of your `AuditContext` that fails on another connection is not covered by it.
- **No dispatch:** the recorder only writes the rows. Dispatch the event yourself if listeners should see it.

Do not record an event that an audited repository already saves: it would be in the log twice.

Reads can be recorded the same way, with an event such as `PatientFileViewed`. The package does not do it for you. Reads can be many: the volume of the table, its retention and its purging are yours to plan.

### Not covered

Relaying events from the table (an outbox worker), a read side for it, retention and purging of rows, logging reads on its own, facts without a known aggregate (a failed login for an unknown address), and writes that bypass the repositories (query builder, `Model::save()`). Those stay with your application.

## Cursor pagination for read models

List endpoints that return read models should paginate with `Infrastructure\Pagination\ReadModelCursorPaginator`. Laravel reads the cursor values from the page items under the ORDER BY column name, so mapping a page with `through()` breaks as soon as the sort column (`account_id`) is not a property of the read model (`id`). `ReadModelCursorPaginator` keeps the source model of every read model and reads the cursor from there:

```php
use Lava83\LaravelDdd\Infrastructure\Pagination\ReadModelCursorPaginator;

$page = ReadModelCursorPaginator::fromPage(
    AccountModel::query()->orderBy('account_id')->cursorPaginate(200),
    fn (AccountModel $model) => AccountReadModel::fromModel($model),
);
```

The result is a regular `Illuminate\Pagination\CursorPaginator`, so `Resource::collection($page)` produces `data`, `links` and `meta` as usual. The ordering must be unique (use the primary key), and no order column may hold NULL: the paginator throws `Pagination\Exceptions\CursorValueIsNull` rather than build a cursor that skips or repeats rows. For an order the client chooses, and for columns that hold NULL, see [Sorting](#sorting).

### Reading a paginated list from an API

`ReadModelCursorPaginator` serves the producing side: it starts from an Eloquent query. The consuming side has no query and no model, only the `data` and `meta` of an API answer and cursor tokens it must not interpret. For that, `Infrastructure\Pagination\ApiCursorPageMapper` reads the answer of a Laravel-style cursor page and returns a `RelayedCursorPaginator`, which hands the tokens on unchanged:

```php
use Lava83\LaravelDdd\Infrastructure\Pagination\ApiCursorPageMapper;

$pages = new ApiCursorPageMapper; // parameter names are configurable: per_page, cursor, filter

$response = $api->get('v1/accounts', $pages->query(
    filter: ['status' => 'active'],
    perPage: 50,
    cursor: $request->query('cursor'),
));

return $pages->fromResponse(
    $response,
    path: '/accounts', // your own endpoint, so the links never point at the API
    mapItem: fn (array $payload) => AccountReadModel::fromArray($payload),
);
```

`Resource::collection($page)` then produces `data`, `links` and `meta` as usual. Nothing is derived from the items, so the read models need no sort column.

The mapper fails loudly with an `ApiException` if the answer is not a cursor page: no `data` list, no `meta`, no integer `meta.per_page`, no `meta.next_cursor` / `meta.prev_cursor` key, or a token that is not a Laravel cursor. A missing `meta` must never read as "last page, no results". An empty cursor string counts as no cursor.

The mapper expects the shape a Laravel resource collection produces. For an API with another shape (other keys, other token format), write a small mapper of your own and build a `RelayedCursorPaginator` from the tokens: the paginator knows no token format.

## Filtering

The base `Model` ships with a filtering layer built on [`indexzer0/eloquent-filtering`](https://github.com/IndexZer0/eloquent-filtering). `Infrastructure\Models\Filter\Builder` composes a set of filters fluently and serialises them — via `toArray()` — to the operator-array shape the model's `filter()` query scope consumes.

### Building and applying filters

```php
use Lava83\LaravelDdd\Infrastructure\Models\Filter\Builder;

$builder = Builder::make()
    ->like('title', 'DDD')
    ->eq('status', 'published')
    ->in('category', ['laravel', 'php'])
    ->gte('reading_time', 5)
    ->isNull('archived_at');

// `filter()` is a query scope from the Filterable trait; each filter must be
// permitted by the model's allowedFilters() list.
$articles = ArticleModel::query()->filter($builder->toArray())->get();
```

`toArray()` produces one MongoDB-style operator entry per filter (`$eq`, `$gte`, `$in`, `$null`, …):

```php
[
    ['type' => '$like', 'target' => 'title',        'value' => 'DDD'],
    ['type' => '$eq',   'target' => 'status',       'value' => 'published'],
    ['type' => '$in',   'target' => 'category',     'value' => ['laravel', 'php']],
    ['type' => '$gte',  'target' => 'reading_time', 'value' => 5],
    ['type' => '$null', 'target' => 'archived_at',  'value' => true],
]
```

### Reconstructing filters from a request

`Builder::fromArray()` is the inverse of `toArray()` — it rebuilds a `Builder` from that array shape, for example from filters that arrive over HTTP. It validates strictly and throws `Filter\Filters\Exceptions\FilterArrayNotValid` on a missing key, an unknown operator, or a value whose type does not match the operator.

Because the check is strict, **carry the filters as JSON rather than as bracket-notation query parameters.** PHP parses every query-string value as a string, so `?filters[0][type]=$gte&filters[0][value]=18` yields the string `"18"` — which the numeric operators (`$gt`, `$gte`, `$lt`, `$lte`) and `$null` reject, while string-friendly operators like `$eq` and `$in` would still pass, making bracket notation deceptively half-working. A JSON payload preserves `int` and `bool`:

```text
GET /api/articles?filters=[{"type":"$like","target":"title","value":"DDD"},{"type":"$eq","target":"status","value":"published"},{"type":"$in","target":"category","value":["laravel","php"]},{"type":"$gte","target":"reading_time","value":5},{"type":"$null","target":"archived_at","value":true}]
```

> URL-encode the `filters` value in practice (`[` → `%5B`, `"` → `%22`, `$` → `%24`, …); it is shown decoded here for readability.

In a `FormRequest`, `AcceptsFilters` does this for JSON and bracket notation alike (see [List requests](#list-requests)). By hand, decode the JSON and hand the array to `fromArray()`:

```php
use Lava83\LaravelDdd\Infrastructure\Models\Filter\Builder;

/** @var array<int, array<string, mixed>> $decoded */
$decoded = json_decode($request->query('filters', '[]'), true, flags: JSON_THROW_ON_ERROR);

$articles = ArticleModel::query()->filter(Builder::fromArray($decoded)->toArray())->get();
```

The request above reconstructs exactly:

```php
Builder::make()
    ->like('title', 'DDD')
    ->eq('status', 'published')
    ->in('category', ['laravel', 'php'])
    ->gte('reading_time', 5)
    ->isNull('archived_at');
```

### Custom filters

Built-in operators cannot express every predicate — for example a tenant scope that is an OR over two columns, or that needs a subquery against another table or connection. Model such predicates as an `indexzer0/eloquent-filtering` **custom filter**: a virtual target implemented inside the model's infrastructure, addressed from the outside purely through the builder. This is the recommended way to express tenant/scope predicates that need cross-table or cross-connection subqueries.

**1. Implement and register the `FilterMethod`.** The constructor parameter is named after the request key (`value`):

```php
use Illuminate\Database\Eloquent\Builder;
use IndexZer0\EloquentFiltering\Filter\Contracts\FilterMethod;
use IndexZer0\EloquentFiltering\Filter\Traits\FilterMethod\FilterContext\CustomFilter;

final class BranchScopeFilter implements FilterMethod
{
    use CustomFilter;

    public function __construct(private readonly int $value) {}

    public static function type(): string
    {
        return '$branchScope';
    }

    public function apply(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereIn('b2b_user_id', fn ($sub) => $sub->select('id')->from('users')->where('branch_id', $this->value))
            ->orWhereIn('b2c_user_id', fn ($sub) => $sub->select('id')->from('users')->where('branch_id', $this->value)));
    }
}
```

```php
// config/eloquent-filtering.php
'custom_filters' => [
    BranchScopeFilter::class,
],
```

**2. Allow it on the model.** `allowedFilters()` remains the authoritative gate: a model that does not list the type rejects it according to the `eloquent-filtering` `suppress` config.

```php
use IndexZer0\EloquentFiltering\Filter\Filterable\Filter;

public function allowedFilters(): AllowedFilterList
{
    return Filter::only(Filter::custom('$branchScope'));
}
```

**3. Build it.** `Builder::custom(string $type, mixed $value = true, ?string $target = null)` accepts a scalar, or a (nested) array/`Collection` of scalars. `target` is optional and only serialised when given:

```php
$filter = Builder::make()->custom('$branchScope', $branch->getKey());
// [['type' => '$branchScope', 'value' => 42]]

AccountModel::query()->filter($filter->toArray())->get();
```

A custom type may not reuse a built-in operator name (`CustomFilterNotValid`), and an invalid value throws `FilterValueNotValid`.

**Reconstructing from a request.** `fromArray()` stays strict: an unknown type throws `FilterArrayNotValid` unless it is listed in the package config. Custom entries do not need a `target`; built-ins still do.

```php
// config/laravel-ddd.php
'filters' => [
    'custom_types' => ['$branchScope'],
],
```

**Merging.** `MergeStrategy::KeepExisting` is unchanged. With `MergeStrategy::Override`, an incoming custom filter replaces existing ones with the same type string and target (no target equals no target).

### Removing client filters (`without()`)

`without(string ...$targets)` returns a new `Builder` without every filter whose target is one of `$targets`, built-in and custom alike. It never changes the builder it is called on, unlike `eq()`, `custom()` and the other operators, which add to the builder in place.

```php
$requested = Builder::make()
    ->eq('status_id', 2)
    ->in('user_type_id', [1, 3])
    ->custom('$b2cUserSearch', 'müller');

$requested->without('status_id')->toArray();
// [
//     ['type' => '$in', 'target' => 'user_type_id', 'value' => [1, 3]],
//     ['type' => '$b2cUserSearch', 'value' => 'müller'],
// ]
```

Custom filters without a target are never removed, an unknown target is a no-op, and `without()` with no arguments returns an equal copy.

`withoutType(string ...$types)` removes custom filters by their type instead, whatever their target, so it also reaches the ones a client sends without a target. Built-in filters are never removed, even when named by their operator (`'$eq'`), and an unknown type is a no-op. Like `without()`, it returns a new `Builder`.

```php
$requested->withoutType('$b2cUserSearch')->toArray();
// [
//     ['type' => '$eq', 'target' => 'status_id', 'value' => 2],
//     ['type' => '$in', 'target' => 'user_type_id', 'value' => [1, 3]],
// ]
```

> Call `without()` and `withoutType()` on client (request) filters only, never on a scope filter. A scope can use the same target as a facet (`branch_id`), and removing it widens what the caller sees.

### Search

`Filter\Methods\TokenSearchFilterMethod` is an abstract custom `FilterMethod` for a free-text search over several columns. Extend it with the custom type and the columns:

```php
use Lava83\LaravelDdd\Infrastructure\Models\Filter\Methods\TokenSearchFilterMethod;

final class B2cUserSearchFilter extends TokenSearchFilterMethod
{
    public static function type(): string
    {
        return '$b2cUserSearch';
    }

    protected function columns(): array
    {
        return ['email', 'data.firstname', 'data.lastname', 'data.personalnr'];
    }
}
```

- The phrase is split on Unicode whitespace. Duplicates are dropped case-insensitively, and only the first `maxTokens()` tokens (default 5) are used. An empty phrase adds no constraint.
- Every token must match (AND). A token matches when any column matches (OR).
- `email` is a column of the model. `data.lastname` is a column of the `data` relation, resolved with `whereHas()`: the part before the last dot is the relation path, which may be nested (`user.data.personalnr`). Columns of one relation path share one subquery per token. The first relation of a path may live on another connection, see [Relations on another connection](#relations-on-another-connection).
- `mode()` returns `SearchMode::Prefix` (`token%`, the default) or `SearchMode::Contains` (`%token%`). Prefix can use a B-tree index on the column, Contains scans it.
- `%`, `_` and `!` in a token are literals. The filter escapes them and adds an explicit `ESCAPE '!'`, so it behaves the same on MySQL/MariaDB (with or without `NO_BACKSLASH_ESCAPES`), SQLite and PostgreSQL.
- Case sensitivity follows the column collation. A `utf8mb4_*_ci` collation on MariaDB matches `müller` to `Müller`, and whether `ß` matches `ss` depends on the collation. SQLite folds ASCII only, and PostgreSQL's `LIKE` is always case-sensitive.
- The value must be a UTF-8 string or an integer. Anything else fails as a `MalformedFilterFormatException`.

**Matching an id exactly.** A search box also takes a pasted id. `exactIntegerColumns()` names the integer columns a token matches by `=` instead of `LIKE`, in the same OR group as the other columns of that token:

```php
protected function columns(): array
{
    return ['email', 'data.lastname'];
}

protected function exactIntegerColumns(): array
{
    return ['id']; // a column of the model, or of a relation: 'data.id'
}
```

`12 müller` then finds the rows whose id is 12 or whose email or last name starts with `12`, and whose email or last name starts with `müller`.

- Only a token of ASCII digits within PHP's integer range is compared, and it is bound as an integer. `12abc`, `-12`, `+12`, `1.0`, `1e3` and a digit string beyond `PHP_INT_MAX` add no comparison; the `LIKE` columns still apply to them. The filter decides this, never the database: MySQL and MariaDB compare a number column with the string `'12abc'` numerically, so it would match the id 12.
- Leading zeros do not count: `007` is 7.
- A column of a relation shares the subquery of that relation with its `LIKE` columns, on another connection too. A relation that only has exact columns is left out for a token that is no whole number.
- A token that no column can match, a word in a filter that only has exact columns, matches no row.
- Without `exactIntegerColumns()` the filter builds the SQL it built before.

Register the type in `eloquent-filtering.custom_filters` and allow it on the model, like any custom filter. **Do not** list it in `laravel-ddd.filters.custom_types`. Let the request read a dedicated `search` parameter and add the filter with `Builder::custom()`, so a client cannot send it through `filters`. In a `FormRequest`, `AcceptsSearch` does this (see [List requests](#list-requests)). By hand:

```php
// config/eloquent-filtering.php
'custom_filters' => [
    B2cUserSearchFilter::class,
],
```

```php
// the model
public function allowedFilters(): AllowedFilterList
{
    return Filter::only(
        Filter::field('status_id', [FilterType::EQUAL, FilterType::IN]),
        Filter::field('user_type_id', [FilterType::EQUAL, FilterType::IN]),
        Filter::custom('$b2cUserSearch'),
    );
}
```

```php
// the request
$requested = Builder::fromArray($decodedFilters);

$search = $request->string('search')->trim()->value();

if ($search !== '') {
    $requested->custom(B2cUserSearchFilter::type(), $search);
}
```

#### Relations on another connection

The first relation of a path may live on another connection whose database is on the same server as the list's. Here the accounts are on `portal`, the B2B user (`customerUser`) on `users_customer`, the B2C user (`serviceUser`) and its profile (`data`) on `users_service`:

```php
protected function columns(): array
{
    return ['identifiers.value', 'customerUser.email', 'serviceUser.email', 'serviceUser.data.personalnr'];
}
```

- A `BelongsTo` becomes `whereIn(<foreign key>, <related query selecting the owner key>)`, a `HasOne` or `HasMany` `whereIn(<local key>, <related query selecting the foreign key>)`. The rest of the path (`data.personalnr`) is a `whereHas()` inside that query.
- Every table in that query gets its database name, nested relations and joined pivot tables included. `whereHas()` alone would look for them in the list's database.
- The related models keep their global scopes (soft deletes) and the constraints of the relation method.
- Other relation types on another connection (`BelongsToMany`, morph relations, `HasOneThrough`/`HasManyThrough`, a one-of-many `HasOne`) throw `RelationNotSearchable`. Relations on the list's connection use `whereHas()` as before.

> **Precondition:** the list's connection must be able to read the other database as `<database>.<table>`, so both databases live on one server and its credentials work for both. That is MySQL and MariaDB. PostgreSQL cannot query across databases, and SQL Server reads `a.b` as schema and table. The package cannot check this. Tables in SQL that is a string already, such as a raw where or a `whereIn` subquery in a global scope of a related model, keep their bare name.

## Facets

Facet counts are counts per value of one attribute of a list, for example how many users each status tab of an admin UI holds. They are counted on the database, with the same base query the list uses for its page.

**Read models (Domain).** `Domain\ReadModels\Facets\FacetReadModel` (`key()`, `buckets()`, `toArray()`) holds `FacetBucketReadModel`s (`value()`, `count()`, `toArray()`):

```php
$facet->toArray();
// [['value' => null, 'count' => 3], ['value' => 1, 'count' => 120], ['value' => 2, 'count' => 7]]
```

Buckets are ordered by value ascending, the null bucket first. A NULL column value is a bucket of its own. Values without rows have no bucket, because a `GROUP BY` cannot know them: **a missing value means 0.**

**Definitions.** `Infrastructure\Models\Facets\FacetDefinition` says what to count:

```php
use Lava83\LaravelDdd\Infrastructure\Models\Facets\FacetDefinition;

FacetDefinition::column('status', 'status_id');           // filter target: status_id
FacetDefinition::column('type', 'user_type_id');          // filter target: user_type_id
FacetDefinition::relation('services', 'services', 'id');  // filter target: services
```

- `column($key, $column, $filterTarget = null)` counts the rows of the list model per value of one of its columns. The filter target defaults to `$column`.
- `relation($key, $relation, $column, $filterTarget = null)` counts the distinct rows of the list model per value of a column of a `HasMany` or `BelongsToMany` relation: a user with two services counts once for each. The filter target defaults to `$relation`. The related model must live on the list model's connection, otherwise `FacetNotCountable` is thrown. The list's keys go into a subquery, never through PHP memory.
- Both take an optional `$filterType` last: the type of a custom filter that is the facet's own filter. A client may send a custom filter without a target, which the filter target cannot match, so the facet would keep its own filter and show only the selected bucket. A built-in operator as `$filterType` throws `CustomFilterNotValid`.

```php
// The status tabs filter with a custom filter the client sends without a target:
// filters=[{"type":"$statusIn","value":[1,2]}] still counts every status.
FacetDefinition::column('status', 'status_id', filterType: '$statusIn');
```

- `expression($key, $expression, $filterTarget, $filterType = null, $bindings = [])` counts the rows of the list model per value of an SQL expression, for tabs that are not the values of one column. The filter target is required, because there is no column to default to. Buckets, ordering, the null bucket, scope and requested filters work as for a column facet, and so does the join rule below. Values that can vary go in as `?` placeholders with `$bindings`.

```php
use Illuminate\Support\Facades\DB;

FacetDefinition::expression('linked_users', DB::raw(
    "CASE
        WHEN accounts.user_customer_id IS NOT NULL AND accounts.user_service_id IS NOT NULL THEN 'both'
        WHEN accounts.user_customer_id IS NOT NULL THEN 'b2b'
        WHEN accounts.user_service_id IS NOT NULL THEN 'b2c'
        ELSE 'none'
    END",
), 'linked_users', filterType: '$eqLinkedUsers');

FacetDefinition::expression('violating', DB::raw('accounts.policy_violation_score > ?'), 'violating', bindings: [0]);
```

> **The expression is raw SQL and goes into the query as written.** Build it in code, never from request input: anyone who controls it can read any table the connection can read, through a subquery in the bucket values. Put every value that can vary into `$bindings` instead of concatenating it, and qualify columns with their table once the base query joins. Clients only pick facets by key (`facets[]`); they never supply a definition.

**Counting.** `FacetCounter::count(Closure $baseQuery, Builder $scope, Builder $requested, FacetDefinition ...$facets)` returns a `Collection<int, FacetReadModel>` in the order of the definitions.

- `$baseQuery` is a `Closure(Filter\Builder): Eloquent\Builder`: the base query of the list page, including `->filter($filter->toArray())`. Eager loads, ordering, limit and offset are dropped before grouping.
- Each facet is counted with `$scope->merge($requested->without($facet->filterTarget()))`, plus `->withoutType($facet->filterType())` when the facet names one: the whole scope, plus every requested filter except the facet's own. The status tabs therefore show how many rows each status holds under the current search and type filter.
- **Keep the scope and the requested filters apart.** The scope (tenant, branch: what the caller may see at all) is never reduced. Merge the two before calling the counter, and a facet on `branch_id` drops the branch scope along with the client's branch filter.
- A column facet groups the list query with `count(*)`, so the base query must not join a to-many table, or a row counts once per joined row. A relation facet groups the related rows with `count(distinct …)`, and the soft-delete scopes of both models stay active.

## Sorting

`Infrastructure\Models\Sort\Sort` is the order of a list: the fields a client asked for, then the key of the list as the tie-breaker. Cursor pagination needs a unique order, so the order ends with the key, or earlier with a field that is unique already.

```php
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Sort;

$sort = Sort::fromArray(['-created_at'], allowed: ['created_at', 'email'], key: 'id');                    // created_at DESC, id DESC
$sort = Sort::fromArray(['email', '-created_at'], allowed: ['created_at', 'email'], key: 'id', unique: ['email']); // email
$sort = Sort::byKey('id'); // no sort requested: the key ascending

$page = ReadModelCursorPaginator::fromPage(
    $sort->apply(UserModel::query()->filter($filter->toArray()))->cursorPaginate($perPage),
    fn (UserModel $model) => UserReadModel::fromModel($model),
);
```

- `fromArray()` throws `Sort\Exceptions\SortNotValid` for a field that is not allowed, a field given twice (`email` and `-email` count as the same field) and a field that is not a non-empty string. In a request, `AcceptsSort` turns these into a 422 (see [List requests](#list-requests)).
- The key follows the direction of the last field: `-created_at` orders by `created_at DESC, id DESC`. Ties of a descending sort therefore come in descending key order.
- The order ends at the first field that is unique: the key itself (`sort[]=-id&sort[]=email` orders by `id DESC` only) or a field in `unique`, such as `email` with a unique index. Fields after it never decide, and no key follows it.
- `apply()` replaces any order the query had and orders by the column names without the table. The cursor parameters are named after these columns, and `cursorParameters()` lists them: `['created_at', 'id']` for the first sort above, `['email']` for the second.
- The cursor rule of `PaginatesByCursor` expects exactly these parameters, so a cursor issued for another sort is a 422 on `cursor`. A cursor of the same columns in the other direction passes, because Laravel's cursor does not record the direction. The page then starts at the cursor row in the new direction.
- `ReadModelCursorPaginator` reads the cursor values from the source models, so a sort column does not have to be a property of the read model.
- `FacetCounter` drops the order before grouping, so the facets do not change with the sort.

### Columns that hold NULL, and columns of a relation

A list can sort by a column that holds NULL, and by a column of a `BelongsTo` or `HasOne` of the list model under a name of its own. A missing related row counts as NULL, so every such relation field may be NULL. Declare them, and page with `Sort::paginate()` instead of `apply()` and `cursorPaginate()`:

```php
$sort = Sort::fromArray(
    $request->input('sort') ?? [],
    allowed: ['created_at', 'closed_at', 'b2b_user_email', 'active_email'],
    key: 'id',
    nullable: ['closed_at'],
    relations: [
        'b2b_user_email' => 'customerUser.email',        // BelongsTo, may live on another connection
        'active_email' => 'activeEmailIdentifier.value', // HasOne with constraints of its own
    ],
);

$page = ReadModelCursorPaginator::fromPage(
    $sort->paginate(AccountModel::query()->filter($filter->toArray()), $perPage),
    fn (AccountModel $model) => AccountReadModel::fromModel($model),
);
```

- **NULL sorts as the greatest value:** last ascending, first descending, the same on MySQL, MariaDB, SQLite and PostgreSQL. Descending is the exact mirror of ascending, so paging back works as paging forward. MySQL, MariaDB and SQLite sort NULL first ascending by themselves, so the order is `ORDER BY CASE WHEN x IS NULL THEN 1 ELSE 0 END, x`; PostgreSQL gets a plain `ORDER BY x`, as it sorts NULL last already. SQL Server takes no alias inside an `ORDER BY` expression, so a relation field does not work there.
- **The cursor carries NULL.** `paginate()` builds the cursor constraint itself: after a value ascending, a nullable field matches greater values and NULL (`x > ? OR x IS NULL`); after NULL, it matches NULL and then the next field (`x IS NULL AND (…)`). It walks every row exactly once forwards and backwards, also when NULL rows span a page border, fill whole pages or the whole list.
- **A relation field** is a correlated subquery, `(SELECT MIN(column) FROM related WHERE <relation> …)`, selected as `laravel_ddd_sort_<name>` and ordered by that alias. The cursor reads its value from there, and its parameter is named after the field. Clients send the name, never the relation path.
  - The relation's own constraints (`->where('driver', 'email')` in the relation method) and the related model's global scopes apply. A row a soft-delete scope hides counts as missing.
  - A `HasOne` that matches more than one row does not duplicate list rows: the smallest value counts, in both directions.
  - The list model's columns stay as they are; the alias overwrites none of them, even when the field is named like one. No join of the related table into the list: filters with unqualified columns, a `whereHas()` on the same relation and eager loads work unchanged, and `FacetCounter` never sees the sort.
  - A relation on another connection of the same server works as in the [search](#relations-on-another-connection): every table of the subquery gets its database name, with the same precondition (MySQL or MariaDB). A one-of-many `HasOne` works only on the list's connection.
  - Anything but `relation.column` throws `Sort\Exceptions\RelationNotSortable` when the sort is built. `AcceptsSort` builds it on every request, sorted or not, so a wrong path fails on the first one. A relation the list model does not have, or one that is not a `BelongsTo` or `HasOne` (`HasMany`, `BelongsToMany`, `MorphTo`, …) throws it when the list is sorted by it.
- **A unique field that may be NULL does not end the order.** NULL is not unique, so the key follows it.
- `nullableCursorParameters()` lists the parameters that may be NULL. The cursor rule of `PaginatesByCursor` accepts NULL for them and for nothing else.
- `apply()` throws `Sort\Exceptions\SortNotApplicable` for an order with a field that may be NULL: Laravel's `cursorPaginate()` would compare with `>` and `<` and skip the NULL rows silently. `paginate()` serves every sort, including those `apply()` serves, and returns the same pages.
- A field that is an alias of the select, such as a `withCount()` column, is compared by its expression in the cursor constraint, because a `WHERE` clause takes no alias. As in Laravel's cursor pagination, the bindings of that expression do not come along: a `withCount()` whose constraint binds a value cannot be sorted by.

**What a relation sort costs.** A relation field is a subquery unless it is declared as joined, see [below](#a-relation-sort-over-a-large-list-the-join). The subquery runs for every row the list query reads, once in the select and again in the cursor constraint, and the database sorts the rows itself, as no index covers a value from another table. On large lists, give a `HasOne` an index on its foreign key and the column, plus the columns of its constraints (`profiles (user_id, personalnr)`, `identifiers (account_id, driver, active, value)`); a `BelongsTo` looks up a primary key. Keep filters selective. A nullable column of the list model also loses its index for the order on MySQL and MariaDB, because they cannot read `ORDER BY CASE … END, x` from an index; the `x IS NULL` in the cursor constraint can in addition keep them from using an index range.

#### A relation sort over a large list: the join

On a list of a million rows the subquery takes seconds, on every page. A relation field declared as joined pages the list through a join instead, when the list is sorted by it first:

```php
$sort = Sort::fromArray(
    $request->input('sort') ?? [],
    allowed: ['created_at', 'b2c_user_email', 'login_email'],
    key: 'id',
    relations: ['b2c_user_email' => 'serviceUser.email', 'login_email' => 'loginIdentifier.value'],
    joined: ['b2c_user_email', 'login_email'],
);

$page = $sort->paginate($query, $perPage);                   // through the join
$page = $sort->withoutJoin()->paginate($query, $perPage);    // through the subquery, for a query that narrows the list
```

- **How.** The database reads the related table in the order of its index on the column, looks up the list rows of each value and stops when the page is full. The related rows are a derived table whose columns are named after the package (`laravel_ddd_sort_join_*`), so an unqualified column in a filter or a scope of the list stays unambiguous, and the list selects its own columns plus `laravel_ddd_sort_<name>`. On MySQL and MariaDB the derived table comes first and the list is joined with `STRAIGHT_JOIN`; left alone, their optimizer starts at the list and sorts the whole join.
- **Several queries per page.** The index serves an order by the value alone; ordering by the value and then the key of the list sorts the whole join again. So `paginate()` reads the page in steps: the rows that tie with the cursor row, the value of the last row of the page (ordered by the value alone), the rows before that value, and the rows of that value in the order of the key. Rows without a value come from a `LEFT JOIN` of their own, in key order, after the values ascending and before them descending. That is up to five small queries instead of one large one. Eager loads run once, for the whole page, and `paginate()` leaves the query it was given untouched.
- **Same pages, same cursors.** The order is the one of the subquery: the smallest value of the related rows, NULL as the greatest value, then the other fields and the key. A cursor of one form works with the other, so the form may change from one request to the next, and cursors issued before the field was joined stay valid.
- **`BelongsTo` and `HasOne`**, on the list's connection or on another one of the same server. A `HasOne` that matches several rows joins the one with the smallest value. Related rows a global scope hides and related rows whose column is NULL count as missing. A one-of-many `HasOne` and a joined field that is not the first of the order use the subquery.
- **It needs an index on the related column**, led by the columns the relation method constrains with `=`: `users (email)`, `identifiers (driver, active, value)`. With an index on the value alone, the database skips the rows of other drivers one by one. The list needs an index on its foreign key (`accounts (user_id)`); a `HasOne` an index on its foreign key and the column (`identifiers (account_id, value)`).
- **Use it for the wide list, not for the narrow one.** The index is read until enough list rows pass the filters of the list. That is fast when most rows pass, and the slower the fewer do: with a filter that leaves three rows, the whole index is read, twice. Measured on MariaDB 11.4 with 1.1 million list rows, 50 per page:

  | list | subquery | join |
  | --- | --- | --- |
  | all rows, `BelongsTo` to 1 million rows | 2.3–3.6 s | 2–10 ms |
  | all rows, constrained `HasOne` over 1.6 million rows | 3.2–5.3 s | 4–10 ms, first page ascending 200 ms |
  | a scope of 9,700 rows (two `whereIn` subqueries) | 190–310 ms | 5–90 ms, single pages 250–340 ms |
  | three rows (`whereIn` on the key) | 1–5 ms | 0.3 s (`BelongsTo`), 6 s (`HasOne`) |

  So decide per query: declare the field as joined only for a request that does not narrow the list (below), or call `withoutJoin()` in the read query when a search or a selective filter applies. The package does not choose by itself; it would have to count the list first.
- A value that many list rows share (a status name) makes each page sort that whole group by the key. The join pays off for columns with few ties, such as an email.
- The first page descending, and the last ascending, look for list rows without a value in key order. In a list where every row has one, that reads the whole list once (one to two seconds per million rows).

In a request, `joinedRelationSortableFields()` of `AcceptsSort` names them:

```php
protected function joinedRelationSortableFields(): array
{
    return $this->filled('search') ? [] : ['b2c_user_email', 'login_email'];
}
```

**Indexes.** An index on the sort column serves the sort in both directions: the index carries the key ascending, and read backwards, descending, which is why the key follows the direction of the last field. A sort by several columns needs an index on them in that order. Declare a column with a unique index as unique: MariaDB does not serve `ORDER BY email, id` from a unique index on `email` and sorts the whole table instead, on every page.

**Traps.**

- **NULL only in declared columns.** Laravel's cursor pagination compares the cursor value with `>` and `<`, which never matches NULL, so the next page would skip or repeat rows. Declare every column that may hold NULL as nullable, and page with `paginate()`. Both paginators throw `Pagination\Exceptions\CursorValueIsNull` instead of putting NULL into a cursor for a column that is not declared, so the mistake fails loudly. The same goes for a nullable column the list query does not select: the model would read it as NULL although the row holds a value.
- **No fractions of a second in a datetime sort column.** A `datetime` cast puts the value into the cursor as `Y-m-d H:i:s`. If the column stores fractions of a second, the next page repeats rows when sorting ascending and skips rows when sorting descending. Sort by such a column only if it stores whole seconds.
- **Only unique columns as unique fields.** The order ends at a unique field, so the next page skips every row that has the same value as the cursor row.

## List requests

The HTTP side of a list endpoint comes as traits for a `FormRequest` in `Infrastructure\Http\Requests\Concerns`, one per concern. A request uses the ones its list accepts and spreads their rules into `rules()`:

| Trait | Parameters | Rules | Read with |
| --- | --- | --- | --- |
| `PaginatesByCursor` | `per_page`, `cursor` | `cursorPaginationRules()` | `perPage()` |
| `AcceptsFilters` | `filters` | `filterRules()` | `filters()` |
| `AcceptsSort` | `sort[]` | `sortRules()` | `sort()` |
| `AcceptsSearch` | `search` | `searchRules()` | `filters()`, `searchPhrase()` |
| `AcceptsFacets` | `facets[]` | `facetRules()` | `facets()` |

```php
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Lava83\LaravelDdd\Infrastructure\Http\Requests\Concerns\AcceptsFacets;
use Lava83\LaravelDdd\Infrastructure\Http\Requests\Concerns\AcceptsFilters;
use Lava83\LaravelDdd\Infrastructure\Http\Requests\Concerns\AcceptsSearch;
use Lava83\LaravelDdd\Infrastructure\Http\Requests\Concerns\AcceptsSort;
use Lava83\LaravelDdd\Infrastructure\Http\Requests\Concerns\PaginatesByCursor;

final class ListUsersRequest extends FormRequest
{
    /** @use AcceptsFacets<UserFacet> */
    use AcceptsFacets;

    use AcceptsFilters;
    use AcceptsSearch;
    use AcceptsSort;
    use PaginatesByCursor;

    public function rules(): array
    {
        return [
            ...$this->cursorPaginationRules(),
            ...$this->filterRules(),
            ...$this->sortRules(),
            ...$this->searchRules(),
            ...$this->facetRules(),
            // A rule of its own: the tenant scope is a filter of the model too, but only the use case sets it.
            'filters.*.target' => ['string', Rule::notIn(['$tenantScope'])],
        ];
    }

    protected function listKey(): string
    {
        return 'id';
    }

    protected function sortableFields(): array
    {
        return ['created_at', 'email'];
    }

    protected function uniqueSortableFields(): array
    {
        return ['email'];
    }

    // Optional: columns that hold NULL, and columns of a to-one relation. Both need Sort::paginate() in the read query.
    protected function nullableSortableFields(): array
    {
        return [];
    }

    protected function relationSortableFields(): array
    {
        return [];
    }

    // Optional: the relation fields that page a large list through a join, see "Sorting".
    protected function joinedRelationSortableFields(): array
    {
        return [];
    }

    protected function searchFilterType(): string
    {
        return UserSearchFilter::type();
    }

    protected function facetEnum(): string
    {
        return UserFacet::class;
    }
}
```

Every error is a 422 on its field: `per_page`, `cursor`, `filters`, `sort` (a field given twice) or `sort.N` (a field that is not allowed or blank), `search`, `facets.N`. Rules check everything, so no trait defines `after()`, `withValidator()` or `prepareForValidation()`, and a request has no validation hook to wire in. A blank parameter (`sort=`, `facets=`, `per_page=`) counts as a missing one, with or without Laravel's `ConvertEmptyStringsToNull` middleware.

**OpenAPI.** With [Scramble](https://scramble.dedoc.co) installed, the package registers extensions for it, and the blocks document themselves: every parameter optional, with the doc comment of its rule as the description; `sort[]` as an array of the sortable fields; `filters` as a JSON string or a list of filter objects; `facets[]` as an array of the facet enum; and the response with `meta.facets` (see **Facets in `meta`** below). Scramble alone cannot get these right: it drops `sort` and `filters` with their descriptions because `sort.*` and `filters.*` have rules, and it does not see the facets that `FacetsResource::addTo()` adds. The extensions apply to every API: the default one and each one registered with `Scramble::registerApi()`, also in the `boot()` of a service provider. Nothing needs wiring by hand, and an API that adds the rule transformers itself still runs each once. The extensions are tested against Scramble 0.13.

**Cursor pagination.**

- `per_page` is an integer from 1 to 200, and 50 if it is missing. Override `defaultPerPage()` and `maxPerPage()` to change that. They are methods, not constants, because a class cannot redefine a constant it got from a trait. Scramble shows the 50 of the trait, in the description and as `@default 50`, so a request with another default documents it in a rule of its own.
- `cursor` must decode and carry exactly the parameters of the order of the list: the key alone, or with `AcceptsSort` the fields of the requested sort (`Sort::cursorParameters()`). A cursor of another order is a 422 on `cursor`, so the read query never throws `UnexpectedValueException` for it. Do not catch that exception around the read query. A parameter may be NULL only for a field that may be NULL (`Sort::nullableCursorParameters()`).

**The key.** `listKey()` is the column the list is ordered by last, unique per row. With `AcceptsSort`, `sort()` carries it to the read query, which calls `$sort->apply()` or `$sort->paginate()` and names no key of its own. Without `AcceptsSort`, the read query orders by its own key, and `listKey()` must name the same column. If it does not, the cursor rule rejects every cursor from the second page on.

**Client filters.** `filters` comes as a JSON string or as a bracket-notation query array. Both give the same `Filter\Builder`. Prefer JSON: bracket notation sends every value as a string, which `$gt`, `$gte`, `$lt`, `$lte` and `$null` reject (see [Reconstructing filters from a request](#reconstructing-filters-from-a-request)).

```text
GET /users?filters=[{"type":"$in","target":"status_id","value":[1,2]}]
GET /users?filters[0][type]=$in&filters[0][target]=status_id&filters[0][value][0]=1&filters[0][value][1]=2
```

- `AcceptsFilters` decodes the JSON in `validationData()`, before the rules run, so the rules of the request on `filters.*` see both forms.
- A request that overrides `validationData()` itself must pass its data through `$this->withDecodedFilters(...)`. If it does not, its rules on `filters.*` never see JSON filters, and `filters()` throws a `LogicException` rather than hand out filters those rules did not check.
- **JSON wins.** Within the query string `filters` has one form, but Laravel merges a JSON body and the query string into one input. If both carry `filters`, a JSON string wins over an array, whichever of the two carries it.
- Invalid JSON, JSON that is not a list, a malformed filter, an unknown operator and a value the operator rejects are a 422 on `filters`.

**Sort.** `sort[]=-created_at&sort[]=email`: the first field sorts first, and a leading `-` sorts descending. Only the `sortableFields()` are allowed, and the OpenAPI spec lists them. List the ones with a unique index in `uniqueSortableFields()` too (none by default), so the sort ends at them and the database can use that index. A column that holds NULL belongs in `nullableSortableFields()`, and a field that is a column of a relation in `relationSortableFields()` as `name => 'relation.column'`, its name in `sortableFields()` as well. With either, the read query pages with `$sort->paginate()`. `joinedRelationSortableFields()` names the relation fields that page a large list through a [join](#a-relation-sort-over-a-large-list-the-join). Without `sort`, `sort()` is the key ascending. See [Sorting](#sorting).

**Search.**

- `search` is a nullable string of at most 100 characters. Override `maxSearchLength()` to change that.
- A trimmed, non-blank phrase ends up in `filters()` as `custom(searchFilterType(), $phrase)`, with or without `AcceptsFilters`: a list can search without accepting `filters`.
- Register the search type in `eloquent-filtering.custom_filters` only, never in `laravel-ddd.filters.custom_types`. `filters` then rejects it, and a client reaches the search only through `search` and its length limit. `filters()` throws a `LogicException` if the type is in `custom_types`.

**Facets.** `facets[]` takes distinct values of a string-backed enum (`facetEnum()`). `facets()` returns the enum cases in the order of the request.

**Errors at read time.** Validation cannot know whether the model allows a filter target. `allowedFilters()` decides that when the read query runs, and throws an `eloquent-filtering` `FilterException`. Wrap the read query in `Infrastructure\Http\ClientFilterErrors::translate()` to turn that into a 422 on `filters`. Every other exception passes through unchanged. Wrap reads only: a write that fails on a filter is not the client's error.

**Facets in `meta`.** `Application\Resources\FacetsResource` renders a `Collection<int, FacetReadModel>` as `{<key>: [{value, count}, …]}`. `FacetsResource::addTo($collection, $facets, $count)` adds the facets to `meta.facets`, next to the cursor meta and to any additional data the collection already has. It does so only if the client asked for facets. Without them, `$count` never runs and no facet query is made. In the OpenAPI spec, the package's Scramble extension for `addTo()` documents the response as the page without and the page with `meta.facets`, and the `@return` array shape of `toArray()` is the schema of the `FacetsResource` component.

### A list endpoint

From the request to the response, with the scope and the client filters kept apart all the way down. The request is the `ListUsersRequest` above.

**Use case.** It builds the scope from who is asking, passes the client filters on untouched and returns the resource:

```php
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Lava83\LaravelDdd\Application\Resources\FacetsResource;
use Lava83\LaravelDdd\Infrastructure\Http\ClientFilterErrors;
use Lava83\LaravelDdd\Infrastructure\Models\Filter\Builder;
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Sort;

final readonly class ListUsersUseCase
{
    public function __construct(
        private UserReadQuery $users,
    ) {}

    public function execute(int $branchId, int $perPage, Sort $sort, Builder $requested, UserFacet ...$facets): AnonymousResourceCollection
    {
        $scope = Builder::make()->eq('branch_id', $branchId);

        return ClientFilterErrors::translate(fn () => FacetsResource::addTo(
            UserResource::collection($this->users->page($scope->merge($requested), $sort, $perPage)),
            $facets,
            fn () => $this->users->facets($scope, $requested, ...$facets),
        ));
    }
}
```

**Read query.** The page and the facets share one base query:

```php
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Lava83\LaravelDdd\Infrastructure\Models\Facets\FacetCounter;
use Lava83\LaravelDdd\Infrastructure\Models\Facets\FacetDefinition;
use Lava83\LaravelDdd\Infrastructure\Models\Filter\Builder;
use Lava83\LaravelDdd\Infrastructure\Models\Sort\Sort;
use Lava83\LaravelDdd\Infrastructure\Pagination\ReadModelCursorPaginator;

final class EloquentUserReadQuery implements UserReadQuery
{
    public function page(Builder $filter, Sort $sort, int $perPage): CursorPaginator
    {
        return ReadModelCursorPaginator::fromPage(
            $sort->apply($this->baseQuery($filter))->cursorPaginate($perPage),
            fn (UserModel $model) => UserReadModelMapper::fromModel($model),
        );
    }

    public function facets(Builder $scope, Builder $requested, UserFacet ...$facets): Collection
    {
        return FacetCounter::count(
            fn (Builder $filter) => $this->baseQuery($filter),
            $scope,
            $requested,
            ...array_map(fn (UserFacet $facet): FacetDefinition => match ($facet) {
                UserFacet::Status => FacetDefinition::column('status', 'status_id'),
                UserFacet::Type => FacetDefinition::column('type', 'user_type_id'),
            }, $facets),
        );
    }

    /**
     * @return EloquentBuilder<UserModel>
     */
    private function baseQuery(Builder $filter): EloquentBuilder
    {
        return UserModel::query()->with('data')->filter($filter->toArray());
    }
}
```

**Controller.** One line:

```php
public function __invoke(ListUsersRequest $request, ListUsersUseCase $useCase): AnonymousResourceCollection
{
    return $useCase->execute($request->user()->branch_id, $request->perPage(), $request->sort(), $request->filters(), ...$request->facets());
}
```

The package does not enforce this split: a controller can do what the use case does here.

```text
GET /users?sort[]=-created_at&search=anna&facets[]=status&facets[]=type&filters=[{"type":"$eq","target":"user_type_id","value":1}]
```

```json
{
    "data": ["…"],
    "links": {"first": null, "last": null, "prev": null, "next": "…"},
    "meta": {
        "path": "…",
        "per_page": 50,
        "next_cursor": "…",
        "prev_cursor": null,
        "facets": {
            "status": [{"value": null, "count": 3}, {"value": 1, "count": 120}, {"value": 2, "count": 7}],
            "type": [{"value": 1, "count": 98}, {"value": 2, "count": 32}]
        }
    }
}
```

A status the list does not contain has no bucket. Fill the tabs from your own status enum, with 0 for a missing value.

## Development

```bash
composer test          # run the Pest test suite
composer test-coverage # run tests with an HTML coverage report
composer format        # apply the Laravel Pint code style
composer lint          # Pint + PHPStan (Larastan) + Deptrac layering
composer qa            # lint + tests
```

## License

The MIT License (MIT). See [LICENSE.md](LICENSE.md) for details.
