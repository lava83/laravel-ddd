<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Audit;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Collection;
use JsonSerializable;
use Lava83\LaravelDdd\Domain\Attributes\Sensitive;
use Lava83\LaravelDdd\Domain\Contracts\DomainEvent;
use Lava83\LaravelDdd\Domain\Contracts\HasSensitiveData;
use Lava83\LaravelDdd\Domain\Entities\Entity;
use Lava83\LaravelDdd\Domain\ValueObjects\Identity\Id;
use Lava83\LaravelDdd\Domain\ValueObjects\ValueObject;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\ValueNotAuditable;
use Ramsey\Uuid\UuidInterface;
use ReflectionClass;
use ReflectionException;

/**
 * Turns payloads and state changes into what the audit log stores as JSON.
 *
 * The rule: scalars and null as they are; an identity as its value; a child
 * entity as its id and its domain state (recursively, redacted); a backed enum
 * as its value; a date as ATOM; a value object as its jsonSerialize(); arrays,
 * collections, Arrayable and JsonSerializable element by element. Anything else
 * throws, so nothing is silently stored as `{}`.
 *
 * @internal
 */
final class AuditSerializer
{
    public const string REDACTED = '[redacted]';

    /**
     * @var array<class-string, list<string>>
     */
    private array $sensitiveProperties = [];

    /**
     * A state change of the entity (its dirty() as captured), per property.
     *
     * @param  Entity<*, *>  $entity  the owner of the properties, for redaction
     * @param  array<string, mixed>  $dirty  `old_{property}` / `new_{property}` pairs
     * @return array<string, array{old: mixed, new: mixed}>
     *
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    public function changes(Entity $entity, array $dirty): array
    {
        $changes = [];

        foreach ($dirty as $key => $value) {
            if (! str_starts_with($key, 'new_')) {
                continue;
            }

            $property = substr($key, 4);

            $changes[$property] = [
                'old' => $this->property($entity, $property, $dirty['old_'.$property] ?? null),
                'new' => $this->property($entity, $property, $value),
            ];
        }

        return $changes;
    }

    /**
     * The domain state of a new entity (its auditState() as captured) as a
     * change from nothing, per property.
     *
     * @param  Entity<*, *>  $entity  the owner of the properties, for redaction
     * @param  array<string, mixed>  $state
     * @return array<string, array{old: null, new: mixed}>
     *
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    public function initialState(Entity $entity, array $state): array
    {
        $changes = [];

        foreach ($state as $property => $value) {
            $changes[$property] = [
                'old' => null,
                'new' => $this->property($entity, $property, $value),
            ];
        }

        return $changes;
    }

    /**
     * The event's payload, redacted: the keys the event names in
     * sensitiveKeys(), and the `old_{property}` / `new_{property}` keys of
     * every #[Sensitive] property of the aggregate, which updateAggregateRoot()
     * puts into the payload of the event it builds.
     *
     * @param  DomainEvent<Id>  $event
     * @param  class-string<Entity<*, *>>  $aggregateClass  the class of the aggregate the event belongs to
     * @return array<string, mixed>
     *
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    public function payload(DomainEvent $event, string $aggregateClass): array
    {
        $sensitiveKeys = $event instanceof HasSensitiveData ? $event->sensitiveKeys() : [];

        foreach ($this->sensitiveProperties($aggregateClass) as $property) {
            $sensitiveKeys[] = 'old_'.$property;
            $sensitiveKeys[] = 'new_'.$property;
        }

        $payload = [];

        foreach ($event->eventData() as $key => $value) {
            $payload[$key] = in_array($key, $sensitiveKeys, true) ? self::REDACTED : $this->value($value);
        }

        return $payload;
    }

    /**
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    public function value(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_scalar($value) => $value,
            $value instanceof Id => $this->value($value->value()),
            $value instanceof UuidInterface => $value->toString(),
            $value instanceof Entity => $this->entity($value),
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
            $value instanceof ValueObject => $this->value($value->jsonSerialize()),
            is_array($value) => $this->list($value),
            $value instanceof Collection => $this->list($value->all()),
            $value instanceof Arrayable => $this->list($value->toArray()),
            $value instanceof JsonSerializable => $this->jsonSerializable($value),
            default => throw ValueNotAuditable::for($value),
        };
    }

    /**
     * @param  Entity<*, *>  $entity
     * @return array{id: mixed, state: array<string, mixed>}
     *
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    private function entity(Entity $entity): array
    {
        $auditState = $entity->auditState();
        $state = [];

        foreach ($auditState['state'] as $property => $value) {
            $state[$property] = $this->property($entity, $property, $value);
        }

        return [
            'id' => $this->value($auditState['id']),
            'state' => $state,
        ];
    }

    /**
     * @param  Entity<*, *>  $entity
     *
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    private function property(Entity $entity, string $property, mixed $value): mixed
    {
        return in_array($property, $this->sensitiveProperties($entity::class), true)
            ? self::REDACTED
            : $this->value($value);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     *
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    private function list(array $values): array
    {
        return array_map(fn (mixed $value): mixed => $this->value($value), $values);
    }

    /**
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    private function jsonSerializable(JsonSerializable $value): mixed
    {
        $serialized = $value->jsonSerialize();

        // An object that serializes to itself would recurse without end.
        if ($serialized === $value) {
            throw ValueNotAuditable::for($value);
        }

        return $this->value($serialized);
    }

    /**
     * The properties marked #[Sensitive] on the entity class and its parents.
     *
     * @param  class-string<Entity<*, *>>  $entityClass
     * @return list<string>
     */
    private function sensitiveProperties(string $entityClass): array
    {
        return $this->sensitiveProperties[$entityClass] ??= $this->findSensitiveProperties($entityClass);
    }

    /**
     * @param  class-string<Entity<*, *>>  $entityClass
     * @return list<string>
     */
    private function findSensitiveProperties(string $entityClass): array
    {
        $properties = [];
        $class = new ReflectionClass($entityClass);

        do {
            foreach ($class->getProperties() as $property) {
                if ($property->getAttributes(Sensitive::class) !== []) {
                    $properties[] = $property->getName();
                }
            }

            $class = $class->getParentClass();
        } while ($class instanceof ReflectionClass);

        return array_values(array_unique($properties));
    }
}
