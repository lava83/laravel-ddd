# Domain layer — `src/Domain/**`

The heart of the architecture. Read this before reviewing or scaffolding anything here.

## Hard rules

- No Eloquent, no HTTP, no database concerns. The one exception is `Entity::fromState(Model $state)` — a permanent, stable exception (the abstract hydration hook every entity implements), covered by the `InfraModel` Deptrac layer. Don't widen it: no other Infrastructure class may be used from the Domain.
- Deptrac allows `Domain → AllowedPrimitives, InfraModel` only, but it cannot see classes outside its layers or any global helper. So `collect()`, `str()`, `now()`, `validator()` and arbitrary vendor imports pass a green run. Purity here is enforced in review, not by CI.
- Everything is immutable: `readonly` on all Value Object properties, `readonly` on entity identity, `readonly class` for Domain Events. No setters — a "change" returns a new instance.
- `CarbonImmutable`, never `Illuminate\Support\Carbon`.
- `declare(strict_types=1);` everywhere. Every property, parameter and return value typed.

## Value Objects

`ValueObject` is `abstract class ValueObject implements JsonSerializable, Stringable`. The two interfaces make `jsonSerialize()` and `__toString()` **mandatory** — omit either and you get a fatal error. So does `abstract protected function validate(): array`, which the base constructor calls: a non-empty result (messages keyed by property name, like `Entity::validate()`) throws `ValidationException::fromArray()`. Everything else below (`value()`, `equals()`, the static factories) is convention. Follow it anyway.

**Every concrete constructor must call `parent::__construct()`**, after assigning the properties `validate()` reads and before deriving anything from them. Forgetting it silently skips validation; `ArchitectureTest` checks the package VOs for it (and that `validate()` is not public), your own VOs are on you.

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

Conventions: private constructor, static factories (`fromString()`, `fromArray()`, `generate()`), validation in `validate()` (never in the factory), `ValidationException` on failure (code 422 by default). A plain `new ValidationException('…')` carries only a message; `ValidationException::fromArray(array<string, list<string>> $errors)` keeps the bag (`errors()`, keyed by property name) and joins all messages with spaces for `getMessage()`.

Package VOs live in `ValueObjects/{Address,Business,Communication,Content,Data,Date,Identity}`. Reuse before adding.

## Identities

`Id` is the identity base: `final protected __construct(int|string|UuidInterface $value)`, plus `static fromValue()`, `static fromString()`, `equals(Id $other)`, `value()`. The constructor is `final protected` — subclasses cannot add constructor parameters. Id rules go into `protected validate(): array`, which reads `$this->value` (`Integer` and `MongoObjectId` do this); the old hook `validate($value): void` is gone.

Concrete identity types are one-liners:

```php
final class ArticleId extends Uuid {}
```

`Uuid` generates UUIDv7 via `generate()`, validates in `fromString()`, and adds prefixing (`withPrefix()`, `fromPrefixed()`), ordering (`compareTo()`, `isBefore()`, `isAfter()`) and display helpers (`shortId()`, `logId()`, `displayId()`).

`Integer` exists for persistence-generated keys. **Trap:** after insert the base repository calls `Entity::idFromPersistence()`, which routes through `updateEntity()` → `applyChanges()` → `ReflectionProperty::setValue()` on an already-initialised property. A promoted `readonly $id` throws `Error: Cannot modify readonly property` there — an `Integer`-keyed aggregate must declare its `$id` non-readonly, which trades away the identity-immutability rule. Prefer `Uuid` identities.

Events recorded before the insert (typically a `…Created` in a `create()` factory) carry the placeholder `0`. `Aggregate::idFromPersistence()` rebinds them: every buffered event whose `aggregateId()` equals the previous id is replaced by `withAggregateId($newId)`, so listeners see the persisted key. This covers both save paths, `Repository::saveEntity()` and `ApiRepository::persistCommands()`, because both reach it through `hydrate()`. Since 2.0 `withAggregateId()` is part of the `DomainEvent` contract, so events that implement only the contract are rebound as well (1.x rebound only events extending the base class).

## Entities and Aggregates

`Entity` is `@template TModel of Model, TId of Id`. Its constructor promotes three `protected` properties, **all with defaults**:

```php
public function __construct(
    protected CarbonImmutable $createdAt = new CarbonImmutable,
    protected ?CarbonImmutable $updatedAt = null,
    protected int $version = 1,
)
```

It validates immediately: if `validate(): array<string, list<string>>` (messages keyed by property name, e.g. `['name' => ['Name is required']]`) returns a non-empty array, the constructor throws `ValidationException::fromArray()`. An override that returns a plain `list<string>` breaks the contract — the exception's `errors()` would carry integer keys.

**The base `validate()` is effectively dead.** It checks `$this->id()->value() === '' || === '0'` with strict comparison against strings, but `Uuid::value()` returns a UUID string and `Integer::value()` returns `int` — neither branch can ever be true. Real invariants must come from a subclass override.

Abstract hooks every concrete entity must implement: `id(): Id` and `static fromState(Model $state): static`.

Use `Aggregate` for aggregate roots — it extends `Entity`, implements `AggregateRoot`, and adds event recording. Note its constructor signature is `__construct(private Collection $domainEvents = new Collection)` and it calls `parent::__construct()` **with no arguments**. An aggregate therefore cannot pass `createdAt` / `updatedAt` / `version` up the chain; those only ever come back through `hydrate()`.

```php
<?php

declare(strict_types=1);

namespace App\Domain\Blog;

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

    public function rename(Title $title): void
    {
        $this->updateAggregateRoot(['title' => $title], ArticleRenamed::class);
    }
}
```

**Trap — serialization silently drops `private` aggregate properties.** `Aggregate::__sleep()` derives its allow-list from `get_object_vars($this)` evaluated in `Aggregate` scope, which cannot see a property declared `private` in a subclass. Serialising an aggregate (queue, cache, session) omits every such property, and `unserialize()` leaves it uninitialised — the first `id()` after a round-trip throws `Error: Typed property … must not be accessed before initialization`. Declare an aggregate's identity and fields `protected`, not `private`. The `Article` sketch above uses `private` for brevity and would lose both properties if serialised.

State changes go through two **protected** helpers — they are internal machinery, not public API:

- `protected Entity::updateEntity(array $changes): Collection` — diffs, applies, then runs `validate()`; only if that passes does it bump version and `updatedAt`. A violated invariant rolls the `old_*` values back (through `applyChanges()`, so only promoted properties), leaves `dirty` as it was and throws `ValidationException` — the entity stays as it was, including the changes of earlier calls. Returns the diff of this call, or an empty one if nothing changed. `idFromPersistence()` runs through the same gate.
- `protected Aggregate::updateAggregateRoot(array $changes, ?string $eventClass = null, ?DomainEvent $event = null): void` — same, plus records an event. Use this in aggregate roots. A rejected change records no event. (The `$eventClass` guard still fires *after* the change was applied — a separate, known non-atomicity.)

**Gotcha:** `applyChanges()` reflects over the constructor and only writes **promoted** constructor properties. A property declared in the class body instead of the constructor signature is silently skipped, and `version`, `createdAt`, `updatedAt`, `domainEvents` are always excluded.

Change tracking keys are prefixed: `collectChanges()` returns the diff of one call as `old_{property}` and `new_{property}` and does not touch `dirty`.

**`dirty` is the sum of every change since the entity was last clean** (constructed, hydrated or saved), not the diff of the last call. `updateEntity()` merges each accepted diff into it: the first `old_*` of a property stays, the last `new_*` wins, and a call that changes nothing adds nothing and takes nothing away. A property back at its first `old_*` value drops out (A → B → A is no change); once `dirty` is empty again, `version` returns to `persistedVersion` and `updatedAt` to its value at the last clean point, so `Repository::saveEntity()` skips the write and the aggregate does not run ahead of its row. The events of such calls are still recorded and dispatched.

`hasChanged()` special-cases `Collection` (element by element, see below), `CarbonImmutable` (timestamp *and* timezone), `Entity` (via `equals()`), `BackedEnum` (via `->value`) and `Stringable` (string cast), in that order.

**A `Collection` property is compared by content.** Keys and their order count, and each element goes through the same type rules — with one exception: an **entity element is compared by its state, not by its identity**. A child collection is normally rebuilt as a whole from input (`update(name, scopes, description)`), and children built that way carry no identity yet; comparing them by identity would mark every such collection dirty, overwrite the reconstituted children with transient ones and leave the repository re-inserting rows that already exist. The trade-off is the mirror image: swapping a child for another one with identical state is not a change. The identity itself is excluded from the comparison via `comparableState()`, which a child entity may override.

What still cannot be seen is an **in-place mutation handed back as the same instance** — `$entity->members()->push(...)` followed by `syncMembers($entity->members())` compares the collection with itself. Build a new collection instead.

`auditState(): array{id: TId, state: array<string, EntityPropertyValue>}` is public: the identity and `comparableState()->all()` (the promoted properties without the identity and the base-class bookkeeping; a child entity that overrides `comparableState()` changes it too). Raw values, no JSON and no redaction: the audit log (`.claude/infrastructure.md`, "Audit log") serializes and redacts it, and calls it recursively for child entities. The name was checked against the consuming applications before it was added in 1.x; an entity with a method of that name would clash.

`hydrate(Model $model)` pulls `created_at`, `updated_at` and `version` back off the row. The base mapper does **not** call it — it has no `toEntity()` at all, so calling `hydrate()` is the consuming mapper's job by convention. `Repository::syncEntityFromModel()` and `ApiRepository` call it again after a write. `hydrate()` ends clean: it empties `dirty` (including the `old_id`/`new_id` that `idFromPersistence()` records for a new key) and makes the hydrated `updatedAt` the baseline A → B → A returns to. It also sets `isPersisted()` from `$model->exists`: true for a row read from the database, after a save and for `RemoteModel::fromAttributes()`, false for a model built in memory. The base mapper relies on it to tell a new entity from one whose row was deleted after loading (see `.claude/infrastructure.md`, Mappers).

## Domain Events

`DomainEvent` is an `abstract readonly class` with a **`final` constructor**: `(Id $aggregateId, Collection|array $eventData = new Collection, int $eventVersion = 1)`. The payload is copied into a fresh `Collection` on the way in and `eventData()` hands out a copy, so neither the caller nor a reader can change the event. The class is generic over the identity (`@template-covariant TId of Id`); concrete events name it with `@extends DomainEvent<ArticleId>`, so `aggregateId()` is typed. Concrete events add no constructor parameters and override only `eventName()` — the single interface member the base leaves unimplemented:

```php
<?php

declare(strict_types=1);

namespace App\Domain\Blog\Events;

/**
 * @extends DomainEvent<ArticleId>
 */
final readonly class ArticleRenamed extends DomainEvent
{
    public function eventName(): string
    {
        return 'domain.article.renamed';
    }
}
```

When you pass `$eventClass` to `updateAggregateRoot()`, it is instantiated as `new $eventClass($this->id(), $changesCollection)` — the payload is the diff of this call with its `old_`/`new_` keys, not the accumulated `dirty`. Need a different payload? Build the event yourself and pass it as the third argument.

`withAggregateId(Id $aggregateId): static` is declared by the contract and returns a copy for another identity of the same aggregate, keeping payload, version and `occurredOn`. In the base class, because the `final` constructor resets `occurredOn`, the copy is built with `newInstanceWithoutConstructor()` and its `readonly` properties are initialised by reflection. An event that implements the contract directly must provide its own (see `UPGRADING.md`). `Aggregate::idFromPersistence()` uses it to move buffered events onto a persisted key (see Identities).

Events are buffered on the aggregate (`recordEvent()`, `uncommittedEvents()`, `hasUncommittedEvents()`, `markEventsAsCommitted()`) and dispatched by the repository after a successful save. `uncommittedEvents()` returns clones; `__clone`, `__sleep` and `__wakeup` deliberately drop the buffer.

`recordEvent()` alone is not enough to get an event published — see the dispatch gate in `.claude/infrastructure.md`.

## Audit attributes

- `Attributes\Sensitive` — `#[Attribute(TARGET_PROPERTY | TARGET_PARAMETER)]`, a `final readonly class` without members. On a promoted constructor property PHP applies it to the parameter and the property; the audit log reads it from the properties of the class and its parents. Its values are stored as `[redacted]` in `changes`, in child entities too, and so are the payload keys `old_<property>` / `new_<property>` of the aggregate's events. Only promoted properties are domain state, so on a property declared in the class body it has no effect.
- `Contracts\HasSensitiveData` — `sensitiveKeys(): list<string>`, opt-in for a domain event: those top-level keys of `eventData()` are stored as `[redacted]`. A separate interface, not a method on the `DomainEvent` contract, which would break every implementer in 1.x.
- Both depend on nothing; the redaction itself lives in Infrastructure. The dispatched event keeps its full data.

## Contracts

`Domain/Contracts` holds the interfaces the infrastructure implements:

- `Repository` — `nextId(): Uuid`, `exists()`, `delete()`, `all()`, `count()`. `save()`, `find()` and `findOrFail()` are **not** in the base contract; declare them on the per-aggregate interface.
- `AggregateRoot` — the event buffer surface.
- `DomainEvent` — `aggregateId()`, `withAggregateId()`, `eventName()`, `occurredOn()`, `eventData()`, `eventVersion()`, `toArray()`.
- `HasSensitiveData` — see "Audit attributes".

## Read models

`ReadModels\ReadModel` is the base of the read side (CQRS lists): plain objects mapped from Eloquent models in Infrastructure, never persisted. It carries a mutable `recentlyCreatedModel` flag with a setter, so a subclass cannot be a `readonly class` (PHP forbids a readonly class extending a non-readonly one). Subclasses use `private readonly` promoted properties instead.

`ReadModels\Facets` holds the counts per value of one attribute of a list (tabs of an admin UI):

- `FacetBucketReadModel(string|int|float|bool|null $value, int $count)` — `value()`, `count()`, `toArray(): array{value, count}`. A NULL column value is a bucket of its own.
- `FacetReadModel(string $key, iterable<FacetBucketReadModel> $buckets = [])` — `key()`, `buckets(): Collection<int, FacetBucketReadModel>` (a copy), `toArray(): list<array{value, count}>`. Sorts on construction: null first, then ascending by `<=>`. That is PHP comparison, not database collation, which only matters for string values. The order lives here and not in SQL, because PostgreSQL sorts NULL last.
- Only values that occur have a bucket: a `GROUP BY` cannot know the others. A missing value means 0, and the consumer fills its tabs from its own enum.
- Built by `Infrastructure\Models\Facets\FacetCounter` (see `.claude/infrastructure.md`, "Facets and search"). The read models themselves depend on `Collection` only.

## Structure

```
Domain/
├── Attributes/     # Sensitive (audit redaction)
├── Contracts/      # Repository, AggregateRoot, DomainEvent, HasSensitiveData interfaces
├── Entities/       # Entity, Aggregate
├── Enums/
├── Events/         # DomainEvent base
├── Exceptions/     # ValidationException, EntityNotFound
├── ReadModels/     # ReadModel base, Facets/
└── ValueObjects/   # by category, plus ValueObject base and Identity/
```
