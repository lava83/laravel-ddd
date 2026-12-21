<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Domain\Entities;

use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Container\CircularDependencyException;
use Illuminate\Support\Collection;
use Lava83\LaravelDdd\Domain\Exceptions\ValidationException;
use Lava83\LaravelDdd\Domain\ValueObjects\Identity\Id;
use Lava83\LaravelDdd\Domain\ValueObjects\ValueObject;
use Lava83\LaravelDdd\Infrastructure\Contracts\EntityMapper;
use Lava83\LaravelDdd\Infrastructure\Contracts\EntityMapperResolverContract;
use Lava83\LaravelDdd\Infrastructure\Models\Model;
use LogicException;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionParameter;
use Stringable;

/**
 * Base class for all entities (both aggregate roots and child entities)
 * Contains common entity functionality without domain event handling
 *
 * @template TModel of Model
 * @template TId of Id
 *
 * @phpstan-type EntityPropertyValue null|bool|string|int|float|array<array-key, mixed>|BackedEnum|Collection<array-key, mixed>|ValueObject|Entity<Model<Entity<*, *>>, Id>|CarbonImmutable
 */
abstract class Entity implements Stringable
{
    private const int DEFAULT_VERSION = 1;

    /**
     * Promoted properties owned by the base class: bookkeeping, never domain state.
     *
     * @var list<string>
     */
    private const array NON_DOMAIN_PROPERTIES = ['version', 'createdAt', 'updatedAt', 'domainEvents', 'persistedVersion'];

    /** @var Collection<string, EntityPropertyValue> */
    protected Collection $dirty;

    /**
     * updatedAt as of the last clean state (construction, load or save).
     * Protected, not private: Aggregate::__sleep() can only name what it sees.
     */
    protected ?CarbonImmutable $cleanUpdatedAt = null;

    /**
     * Hydrated from a stored row: a missing row then means it was deleted, not
     * that the entity is new. Protected for the same reason as cleanUpdatedAt.
     */
    protected bool $persisted = false;

    /**
     * @throws ValidationException
     */
    public function __construct(
        protected CarbonImmutable $createdAt = new CarbonImmutable,
        protected ?CarbonImmutable $updatedAt = null,
        protected int $version = self::DEFAULT_VERSION,
        protected int $persistedVersion = self::DEFAULT_VERSION,
    ) {
        $errors = $this->validate();

        if ($errors !== []) {
            throw ValidationException::fromArray($errors);
        }

        $this->markClean();
    }

    /**
     * String representation for debugging
     */
    public function __toString(): string
    {
        return sprintf('%s[id=%s, version=%d]', static::class, $this->id()->value(), $this->version);
    }

    /**
     * Get the entity's unique identifier
     * Must be implemented by concrete entities
     *
     * @todo here we expect only an Id not the types of it
     *
     * @return TId
     */
    abstract public function id(): Id;

    /**
     * @param  TModel  $state
     */
    abstract public static function fromState(Model $state): static;

    /**
     * @param  TId  $id
     *
     * @throws ReflectionException
     * @throws ValidationException
     */
    public function idFromPersistence(Id $id): void
    {
        $this->updateEntity([
            'id' => $id,
        ]);
    }

    /**
     * Compare entities by ID for equality
     *
     * @param  self<TModel, TId>  $other
     */
    public function equals(self $other): bool
    {
        if ($other::class !== static::class) {
            return false;
        }

        return $this->id()->equals($other->id());
    }

    /**
     * Timestamps Management
     */
    public function createdAt(): CarbonImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): CarbonImmutable
    {
        return $this->updatedAt ?? $this->createdAt;
    }

    /**
     * Optimistic Locking Support
     */
    public function version(): int
    {
        return $this->version;
    }

    public function persistedVersion(): int
    {
        return $this->persistedVersion;
    }

    public function isPersisted(): bool
    {
        return $this->persisted;
    }

    /**
     * @param  TModel  $model
     *
     * @throws ReflectionException
     */
    public function hydrate(Model $model): void
    {
        if ($model->getKeyType() === 'int') {
            $this->idFromPersistence($this->id()::fromValue((int) $model->getKey()));
        } else {
            $this->idFromPersistence($this->id()::fromString((string) $model->getKey()));
        }

        // A value check, not hasAttribute(): the base model casts these columns, so
        // Eloquent reports them as present even when the source never carried them
        // (an API payload, a partial select). Absent values leave the entity as is.
        /** @var ?CarbonInterface $createdAtOnModel */
        $createdAtOnModel = $model->getAttribute('created_at');

        if ($createdAtOnModel !== null) {
            $this->createdAt = $createdAtOnModel->toImmutable();
        }

        if ($model->hasAttribute('updated_at')) {
            /**
             * @var ?CarbonInterface $updatedAtOnModel
             */
            $updatedAtOnModel = $model->getAttribute('updated_at');
            $this->updatedAt = filled($updatedAtOnModel)
                ? $updatedAtOnModel->toImmutable()
                : null;
        }

        $versionOnModel = $model->getAttribute('version');

        if ($versionOnModel !== null) {
            $this->version = (int) $versionOnModel;
            $this->persistedVersion = (int) $versionOnModel;
        }

        // A model built in memory (new Model([...])) does not exist, so the
        // entity stays new and its first save inserts.
        $this->persisted = $model->exists;

        // The entity now matches the model: nothing is left to persist.
        $this->markClean();
    }

    /**
     * Convert entity to array for persistence
     *
     * @return array{id: string, created_at: string, updated_at: null|string, version: int}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id()->value(),
            'created_at' => $this->createdAt->format('Y-m-d H:i:s'),
            'updated_at' => $this->updatedAt?->format('Y-m-d H:i:s'),
            'version' => $this->version,
        ];
    }

    /**
     * Check if entity was recently created (within last minute)
     */
    public function isRecentlyCreated(): bool
    {
        $oneMinuteAgo = CarbonImmutable::now()->subMinute();

        return $this->createdAt >= $oneMinuteAgo;
    }

    /**
     * Check if entity was recently updated (within last minute)
     */
    public function isRecentlyUpdated(): bool
    {
        if (! $this->updatedAt instanceof CarbonImmutable) {
            return false;
        }

        $oneMinuteAgo = CarbonImmutable::now()->subMinute();

        return $this->updatedAt >= $oneMinuteAgo;
    }

    /**
     * Get entity age in seconds
     */
    public function ageInSeconds(): int
    {
        return CarbonImmutable::now()->getTimestamp() - $this->createdAt->getTimestamp();
    }

    /**
     * Check if entity is older than specified duration
     */
    public function isOlderThan(string $duration): bool
    {
        $threshold = CarbonImmutable::now()->sub($duration);

        return $this->createdAt < $threshold;
    }

    /**
     * Validate entity state
     * Override in child classes for specific validation
     *
     * @return array<string, list<string>> Messages keyed by property name
     */
    public function validate(): array
    {
        $errors = [];

        if ($this->id()->value() === '' || $this->id()->value() === '0') {
            $errors['id'][] = 'Entity must have an ID';
        }

        return $errors;
    }

    /**
     * Check if entity is valid
     */
    public function isValid(): bool
    {
        return $this->validate() === [];
    }

    /**
     * Get entity metadata for auditing
     *
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        return [
            'entity_type' => static::class,
            'entity_id' => $this->id()->value(),
            'version' => $this->version,
            'created_at' => $this->createdAt()->format(DateTimeInterface::ATOM),
            'updated_at' => $this->updatedAt()->format(DateTimeInterface::ATOM),
            'age_seconds' => $this->ageInSeconds(),
        ];
    }

    /**
     * The entity as the audit log stores it: its identity and its domain state
     * (the promoted properties, as comparableState() gives them).
     *
     * @return array{id: TId, state: array<string, EntityPropertyValue>}
     *
     * @throws ReflectionException
     */
    public function auditState(): array
    {
        return [
            'id' => $this->id(),
            'state' => $this->comparableState()->all(),
        ];
    }

    public function isDirty(): bool
    {
        // Not isNotEmpty(): Laravel declares that it asserts first() to be a value, and as a value may be NULL, PHPStan reads the call as always true.
        return $this->dirty->count() > 0;
    }

    /**
     * @return Collection<string, EntityPropertyValue>
     */
    public function dirty(): Collection
    {
        return $this->dirty;
    }

    /**
     * @return TModel
     *
     * @throws CircularDependencyException
     * @throws BindingResolutionException
     */
    public function toState(): Model
    {
        return $this->entityMapper()
            ->toModel($this);
    }

    /**
     * @return EntityMapper<static, TModel>
     *
     * @throws CircularDependencyException
     * @throws BindingResolutionException
     */
    public function entityMapper(): EntityMapper
    {
        /** @var EntityMapper<static, TModel> $mapper */
        $mapper = app(EntityMapperResolverContract::class)
            ->resolve($this::class);

        return $mapper;
    }

    protected function touch(): void
    {
        $this->updatedAt = CarbonImmutable::now();

        $this->version++;
    }

    /**
     * Helper method for child entities to update themselves
     *
     * @param  Collection<string, EntityPropertyValue>|array{}|array<string, EntityPropertyValue>  $changes  Key-value pairs of changes made to the aggregate
     * @return Collection<string, EntityPropertyValue> The diff of this call; dirty() holds every change since the entity was last clean
     *
     * @throws ReflectionException
     * @throws ValidationException When the changed state violates an invariant; the entity is left untouched
     */
    protected function updateEntity(Collection|array $changes): Collection
    {
        $changes = $this->collectChanges($changes instanceof Collection ? $changes->all() : $changes);

        if ($changes->toArray() === []) {
            return $changes;
        }

        $this->applyChanges($changes);

        $errors = $this->validate();

        if ($errors !== []) {
            $this->applyChanges($this->reverted($changes));

            throw ValidationException::fromArray($errors);
        }

        $this->touch();
        $this->mergeIntoDirty($changes);

        return $changes;
    }

    /**
     * Adds the diff of one updateEntity() call to the dirty state: the first
     * old_ value of a property stays, the last new_ value wins. A property back
     * at its first old_ value drops out, and once none is left, version and
     * updatedAt return to their clean values, so A -> B -> A leaves no trace.
     *
     * @param  Collection<string, EntityPropertyValue>  $changes
     */
    private function mergeIntoDirty(Collection $changes): void
    {
        foreach ($changes as $key => $newValue) {
            if (! str_starts_with($key, 'new_')) {
                continue;
            }

            $property = substr($key, 4);
            $original = $this->dirty->has('old_'.$property)
                ? $this->dirty->get('old_'.$property)
                : $changes->get('old_'.$property);

            if ($this->hasChanged($original, $newValue)) {
                $this->dirty->put('old_'.$property, $original);
                $this->dirty->put('new_'.$property, $newValue);
            } else {
                $this->dirty->forget(['old_'.$property, 'new_'.$property]);
            }
        }

        if ($this->dirty->toArray() === []) {
            $this->version = $this->persistedVersion;
            $this->updatedAt = $this->cleanUpdatedAt;
        }
    }

    /**
     * Turns the recorded diff around: every `old_{property}` becomes the
     * `new_{property}` that applyChanges() writes back.
     *
     * @param  Collection<string, EntityPropertyValue>  $changes
     * @return Collection<string, EntityPropertyValue>
     */
    private function reverted(Collection $changes): Collection
    {
        return $changes
            ->filter(fn (mixed $value, string $key): bool => str_starts_with($key, 'old_'))
            ->mapWithKeys(fn (mixed $value, string $key): array => ['new_'.substr($key, 4) => $value]);
    }

    /**
     * Collects changes between current entity state and new values, without
     * touching the dirty state
     *
     * @param  array<string, EntityPropertyValue>  $newValues  Key-value pairs of new values to compare
     * @return Collection<string, EntityPropertyValue> Collection of changes with 'old_' and 'new_' prefixes
     *
     * @throws ReflectionException
     */
    protected function collectChanges(array $newValues): Collection
    {
        /** @var Collection<string, EntityPropertyValue> $changes */
        $changes = collect();

        foreach ($newValues as $property => $newValue) {
            $currentValue = $this->getPropertyValue($property);

            if ($this->hasChanged($currentValue, $newValue)) {
                $changes->put('old_'.$property, $currentValue);
                $changes->put('new_'.$property, $newValue);
            }
        }

        return $changes;
    }

    protected function hasChanged(mixed $current, mixed $new): bool
    {
        if ($current instanceof Collection && $new instanceof Collection) {
            return $this->collectionHasChanged($current, $new);
        }

        if ($current instanceof CarbonImmutable && $new instanceof CarbonImmutable) {
            return $this->carbonHasChanged($current, $new);
        }

        if ($current instanceof Entity && $new instanceof Entity) {
            return ! $current->equals($new);
        }

        if ($current instanceof BackedEnum && $new instanceof BackedEnum) {
            return $current->value !== $new->value;
        }

        if ($current instanceof Stringable) {
            return (string) $current !== (string) $new;
        }

        return $current !== $new;
    }

    /**
     * Compares two collections element by element.
     *
     * A Collection is Stringable, so without this branch it would be compared by
     * its JSON cast - and a child entity that exposes no public state encodes as
     * `{}`, which hides every replacement of equal size. diffAssoc() is no
     * better: array_diff_assoc() casts each element to string as well.
     *
     * Keys and their order are part of the comparison; the elements themselves
     * go through the same type rules as any other property.
     *
     * @param  Collection<array-key, mixed>  $current
     * @param  Collection<array-key, mixed>  $new
     *
     * @throws ReflectionException
     */
    private function collectionHasChanged(Collection $current, Collection $new): bool
    {
        if ($current->count() !== $new->count()) {
            return true;
        }

        if ($current->collect()->keys()->all() !== $new->collect()->keys()->all()) {
            return true;
        }

        foreach ($current as $key => $currentElement) {
            if ($this->elementHasChanged($currentElement, $new->get($key))) {
                return true;
            }
        }

        return false;
    }

    /**
     * An element of a collection is compared like any other value - except for
     * an entity, which is compared by its state rather than by its identity.
     *
     * A collection of child entities is usually rebuilt as a whole from input,
     * and children built that way carry no identity yet. Comparing them by
     * identity would report every such collection as changed, apply the
     * transient children over the reconstituted ones and leave the repository
     * inserting rows that already exist. The trade-off: a replacement that
     * changes nothing but the identity of a child is not a change.
     *
     * @throws ReflectionException
     */
    private function elementHasChanged(mixed $current, mixed $new): bool
    {
        if ($current instanceof self && $new instanceof self) {
            return $this->entityStateHasChanged($current, $new);
        }

        return $this->hasChanged($current, $new);
    }

    /**
     * @param  self<Model<self<*, *>>, Id>  $current
     * @param  self<Model<self<*, *>>, Id>  $new
     *
     * @throws ReflectionException
     */
    private function entityStateHasChanged(self $current, self $new): bool
    {
        if ($current::class !== $new::class) {
            return true;
        }

        $newState = $new->comparableState();

        return $current->comparableState()
            ->contains(fn (mixed $value, string $property): bool => $this->hasChanged($value, $newState->get($property)));
    }

    /**
     * The entity's own domain state: every promoted property except the
     * identity, which the base class compares separately.
     *
     * @return Collection<string, EntityPropertyValue>
     *
     * @throws ReflectionException
     */
    protected function comparableState(): Collection
    {
        return $this->promotedProperties()
            ->reject(fn (string $property): bool => $property === 'id')
            ->mapWithKeys(fn (string $property): array => [$property => $this->getPropertyValue($property)]);
    }

    /**
     * The names of the promoted constructor properties that carry domain state.
     *
     * @return Collection<int, string>
     *
     * @throws ReflectionException
     */
    private function promotedProperties(): Collection
    {
        $constructor = $this->reflectionClass()->getConstructor();

        if (! $constructor instanceof ReflectionMethod) {
            return collect();
        }

        return collect($constructor->getParameters())
            ->filter(fn (ReflectionParameter $parameter): bool => $parameter->isPromoted())
            ->map(fn (ReflectionParameter $parameter): string => $parameter->getName())
            ->reject(fn (string $property): bool => in_array($property, self::NON_DOMAIN_PROPERTIES, true))
            ->values();
    }

    protected function updateDirtyEntity(): void
    {
        throw new LogicException('updateDirtyEntity must be implemented in child classes to apply changes');
    }

    /**
     * Applies changes from a collection to the aggregate's properties using reflection
     * Automatically maps properties based on naming convention
     *
     * @param  Collection<string, EntityPropertyValue>  $changes  Collection with keys like 'new_{propertyName}'
     * @param  array<string, callable>  $customSetters  Optional custom setters for specific properties
     *
     * @throws ReflectionException
     */
    protected function applyChanges(Collection $changes, array $customSetters = []): void
    {
        foreach ($this->promotedProperties() as $propertyName) {
            $changeKey = 'new_'.$propertyName;

            if (! $changes->has($changeKey)) {
                continue;
            }

            $value = $changes->get($changeKey);

            // Use custom setter if provided
            if (isset($customSetters[$propertyName])) {
                $customSetters[$propertyName]($value);

                continue;
            }

            $this->setPropertyValue($propertyName, $value);
        }
    }

    private function markClean(): void
    {
        $this->dirty = collect();
        $this->cleanUpdatedAt = $this->updatedAt;
    }

    /**
     * @param  EntityPropertyValue  $value
     *
     * @throws ReflectionException
     */
    protected function setPropertyValue(
        string $property,
        null|bool|string|int|float|array|BackedEnum|Collection|ValueObject|Entity|CarbonImmutable $value,
    ): void {
        $reflectionClass = $this->reflectionClass();

        $this->ensurePropertyExists($property);

        $reflectionProperty = $reflectionClass->getProperty($property);
        $reflectionProperty->setValue($this, $value);
    }

    /**
     * @return EntityPropertyValue
     *
     * @throws ReflectionException
     */
    protected function getPropertyValue(string $property): null|bool|string|int|float|array|BackedEnum|Collection|ValueObject|Entity|CarbonImmutable
    {
        $reflectionClass = $this->reflectionClass();

        $this->ensurePropertyExists($property);

        $reflectionProperty = $reflectionClass->getProperty($property);

        /** @var EntityPropertyValue $value */
        $value = $reflectionProperty->getValue($this);

        return $value;
    }

    /**
     * @throws ReflectionException
     */
    private function ensurePropertyExists(string $property): void
    {
        $reflectionClass = $this->reflectionClass();

        if (! $reflectionClass->hasProperty($property)) {
            throw new LogicException("Property {$property} does not exist on ".static::class);
        }
    }

    /**
     * @return ReflectionClass<$this>
     *
     * @throws ReflectionException
     */
    private function reflectionClass(): ReflectionClass
    {
        return once(fn (): ReflectionClass => new ReflectionClass($this));
    }

    private function carbonHasChanged(CarbonImmutable $current, CarbonImmutable $new): bool
    {
        return $this->carbonTimestampDiffers($current, $new) || $this->carbonTimezoneDiffers($current, $new);
    }

    private function carbonTimestampDiffers(CarbonImmutable $current, CarbonImmutable $new): bool
    {
        return $current->getTimestamp() !== $new->getTimestamp();
    }

    private function carbonTimezoneDiffers(CarbonImmutable $current, CarbonImmutable $new): bool
    {
        return $current->getTimezone()->getName() !== $new->getTimezone()->getName();
    }
}
