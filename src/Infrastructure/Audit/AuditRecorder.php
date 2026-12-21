<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Audit;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use JsonException;
use Lava83\LaravelDdd\Domain\Contracts\DomainEvent;
use Lava83\LaravelDdd\Domain\Entities\Aggregate;
use Lava83\LaravelDdd\Domain\ValueObjects\Identity\Id;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\AggregateTypeNotMapped;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\NotAnAggregate;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\ValueNotAuditable;
use ReflectionException;
use Throwable;

/**
 * Writes audit rows for domain events that belong to an aggregate but are no
 * save of it, such as a login. It neither loads nor saves the aggregate and
 * does not dispatch the events. An event that an audited repository saves is
 * already recorded there and must not be recorded a second time.
 */
final readonly class AuditRecorder
{
    public function __construct(private ?string $connection = null) {}

    /**
     * A recorder that writes on the given connection, null being the default
     * one. The audit table must exist there.
     */
    public function onConnection(?string $name): self
    {
        return new self($name);
    }

    /**
     * Writes one row per event; the events of one call are one change set.
     *
     * Everything runs in a transaction of its own: a savepoint when the caller
     * has one open on the connection, so the rows are rolled back with the
     * caller, and a caller that must not fail because of the audit log can wrap
     * the call in rescue() and still commit its own writes. That includes the
     * AuditContext, which may query the same connection. All rows are built
     * before the first is inserted, so a faulty event leaves nothing written.
     *
     * @param  class-string<Aggregate<*, *>>  $aggregateClass
     * @param  DomainEvent<Id>  $event
     * @param  DomainEvent<Id>  ...$further
     *
     * @throws NotAnAggregate
     * @throws AggregateTypeNotMapped
     * @throws ValueNotAuditable
     * @throws JsonException
     * @throws ReflectionException
     * @throws Throwable
     */
    public function record(string $aggregateClass, DomainEvent $event, DomainEvent ...$further): void
    {
        // The class-string type is only a PHPDoc promise; a caller without static
        // analysis can pass any class, also one that is in the AggregateTypeMap.
        // @phpstan-ignore function.alreadyNarrowedType
        if (! is_subclass_of($aggregateClass, Aggregate::class)) {
            throw NotAnAggregate::for($aggregateClass);
        }

        $connection = DB::connection($this->connection);

        $connection->transaction(function () use ($aggregateClass, $connection, $event, $further): void {
            // Resolved on each call: it holds the AuditContext, which is bound per
            // request or job, while a recorder may live longer than that.
            $changeSet = app(AuditLog::class)->changeSetForRecording($aggregateClass, $connection);

            $changeSet->insert($changeSet->recordedRows(new Collection([$event, ...$further])));
        });
    }
}
