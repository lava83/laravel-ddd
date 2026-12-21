<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Audit;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use JsonException;
use Lava83\LaravelDdd\Domain\Contracts\DomainEvent;
use Lava83\LaravelDdd\Domain\Entities\Aggregate;
use Lava83\LaravelDdd\Domain\ValueObjects\Identity\Id;
use Lava83\LaravelDdd\Infrastructure\Audit\Enums\AuditOperation;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\ValueNotAuditable;
use Ramsey\Uuid\Uuid;
use ReflectionException;
use stdClass;

/**
 * The audit rows of one save, one delete or one call of the AuditRecorder.
 * Everything that is the same on every row of it (id, aggregate type, state
 * change, actor, context) is fixed when the change set is opened, before the
 * aggregate is written: the state change is gone once the write has hydrated
 * the aggregate. The state change is held as raw values and serialized only
 * when the rows are built, so a child entity that got its key during the write
 * is stored with that key.
 *
 * @internal
 */
final readonly class AuditChangeSet
{
    private const string DATE_FORMAT = 'Y-m-d H:i:s.u';

    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * @param  class-string<Aggregate<*, *>>  $aggregateClass
     * @param  Closure(): (array<string, array{old: mixed, new: mixed}>|null)  $changes  serializes the state change captured on opening
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        private ConnectionInterface $connection,
        private string $table,
        private AuditSerializer $serializer,
        private string $id,
        private string $aggregateClass,
        private string $aggregateType,
        private Closure $changes,
        private ?AuditActor $actor,
        private array $context,
        private CarbonImmutable $openedAt,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    /**
     * One row per event; without events one row without an event name, if the
     * operation created or deleted the aggregate or changed its state.
     *
     * @param  Aggregate<*, *>  $aggregate
     * @param  Collection<array-key, DomainEvent<Id>>  $events
     * @return list<array<string, mixed>>
     *
     * @throws JsonException
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    public function rows(Aggregate $aggregate, AuditOperation $operation, Collection $events, ?int $version): array
    {
        $changes = ($this->changes)();

        if ($events->count() > 0) {
            return $events
                ->values()
                ->map(fn (DomainEvent $event): array => $this->row($aggregate->id(), $operation, $version, $changes, $event))
                ->all();
        }

        if (in_array($operation, [AuditOperation::Created, AuditOperation::Deleted], true) || ($changes ?? []) !== []) {
            return [$this->row($aggregate->id(), $operation, $version, $changes, null)];
        }

        return [];
    }

    /**
     * One row per event that belongs to the aggregate but is no write of it. The
     * event names the aggregate; its version is not known.
     *
     * @param  Collection<array-key, DomainEvent<Id>>  $events
     * @return list<array<string, mixed>>
     *
     * @throws JsonException
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    public function recordedRows(Collection $events): array
    {
        return $events
            ->values()
            ->map(fn (DomainEvent $event): array => $this->row($event->aggregateId(), AuditOperation::Recorded, null, null, $event))
            ->all();
    }

    /**
     * Runs a write of this change set that must not take the caller down: in a
     * transaction of its own (a savepoint when the caller has one open on the
     * connection, so a failing statement does not abort the caller's
     * transaction on PostgreSQL), with a failure reported instead of thrown.
     *
     * @param  Closure(self): void  $write
     */
    public function attempt(Closure $write): void
    {
        rescue(fn () => $this->connection->transaction(fn () => $write($this)));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function insert(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $recordedAt = CarbonImmutable::now()->format(self::DATE_FORMAT);

        $this->connection->table($this->table)->insert(
            array_map(fn (array $row): array => [...$row, 'recorded_at' => $recordedAt], $rows),
        );
    }

    /**
     * Sets identity and version the aggregate has after the change on every
     * row of the change set already written (API-backed saves learn both only
     * from the last response).
     *
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    public function rebind(Id $aggregateId, int $version): void
    {
        $this->connection->table($this->table)
            ->where('change_set_id', $this->id)
            ->update([
                'aggregate_id' => $this->identity($aggregateId),
                'aggregate_version' => $version,
            ]);
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>|null  $changes
     * @param  DomainEvent<Id>|null  $event
     * @return array<string, mixed>
     *
     * @throws JsonException
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    private function row(Id $aggregateId, AuditOperation $operation, ?int $version, ?array $changes, ?DomainEvent $event): array
    {
        return [
            'id' => Uuid::uuid7()->toString(),
            'change_set_id' => $this->id,
            'aggregate_type' => $this->aggregateType,
            'aggregate_id' => $this->identity($aggregateId),
            'aggregate_version' => $version,
            'operation' => $operation->value,
            'event_name' => $event?->eventName(),
            'event_version' => $event?->eventVersion(),
            'payload' => $event instanceof DomainEvent ? $this->json($this->serializer->payload($event, $this->aggregateClass)) : null,
            'changes' => $changes === null ? null : $this->json($changes),
            'actor_type' => $this->actor?->type(),
            'actor_id' => $this->actor instanceof AuditActor ? (string) $this->actor->id() : null,
            'context' => $this->context === [] ? null : $this->json($this->serializer->value($this->context)),
            'occurred_on' => $this->date($event?->occurredOn() ?? $this->openedAt),
        ];
    }

    /**
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    private function identity(Id $id): string
    {
        /** @var int|string $value */
        $value = $this->serializer->value($id);

        return (string) $value;
    }

    /**
     * A JSON object, also when empty: `{}`, never `[]`.
     *
     * @throws JsonException
     */
    private function json(mixed $data): string
    {
        return json_encode($data === [] ? new stdClass : $data, self::JSON_FLAGS);
    }

    private function date(DateTimeInterface $date): string
    {
        return $date->format(self::DATE_FORMAT);
    }
}
