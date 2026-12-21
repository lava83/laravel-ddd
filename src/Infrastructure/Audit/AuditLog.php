<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Audit;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\ConnectionInterface;
use Lava83\LaravelDdd\Domain\Entities\Aggregate;
use Lava83\LaravelDdd\Infrastructure\Audit\Enums\AuditOperation;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\AggregateTypeNotMapped;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\ValueNotAuditable;
use Lava83\LaravelDdd\Infrastructure\Contracts\AuditContext;
use Ramsey\Uuid\Uuid;
use ReflectionException;

/**
 * Opens the change sets of audited repositories.
 *
 * @internal
 */
final readonly class AuditLog
{
    public function __construct(
        private AuditContext $context,
        private AuditSerializer $serializer,
        private Config $config,
    ) {}

    /**
     * Must run before the aggregate is written: it captures the state change,
     * which the write's hydrate() clears. The captured values are serialized
     * once here, as a check, and again when the rows are built after the write,
     * so a child entity keyed during the write is stored with its key. A missing
     * type alias and a state value the serialization rule cannot store throw
     * here, before anything is written or sent.
     *
     * @param  Aggregate<*, *>  $aggregate
     * @param  array<string, array{old: mixed, new: mixed}>|null  $changes  given instead of the aggregate's own state change
     *
     * @throws AggregateTypeNotMapped
     * @throws ReflectionException
     * @throws ValueNotAuditable
     */
    public function changeSet(
        Aggregate $aggregate,
        ConnectionInterface $connection,
        AuditOperation $operation,
        ?array $changes = null,
    ): AuditChangeSet {
        $aggregateType = AggregateTypeMap::aliasFor($aggregate::class);
        $serializedChanges = $changes === null ? $this->changes($aggregate, $operation) : fn (): array => $changes;

        $serializedChanges();

        return new AuditChangeSet(
            connection: $connection,
            table: $this->table(),
            serializer: $this->serializer,
            id: Uuid::uuid7()->toString(),
            aggregateType: $aggregateType,
            changes: $serializedChanges,
            actor: $this->context->actor(),
            context: $this->context->context(),
            openedAt: CarbonImmutable::now(),
        );
    }

    /**
     * Captures the raw state change now and serializes it on each call.
     *
     * @param  Aggregate<*, *>  $aggregate
     * @return Closure(): (array<string, array{old: mixed, new: mixed}>|null)
     *
     * @throws ReflectionException
     */
    private function changes(Aggregate $aggregate, AuditOperation $operation): Closure
    {
        if ($operation === AuditOperation::Created) {
            $state = $aggregate->auditState()['state'];

            return fn (): array => $this->serializer->initialState($aggregate, $state);
        }

        if ($operation === AuditOperation::Deleted) {
            return fn (): null => null;
        }

        $dirty = $aggregate->dirty()->all();

        return function () use ($aggregate, $dirty): ?array {
            $changes = $this->serializer->changes($aggregate, $dirty);

            return $changes === [] ? null : $changes;
        };
    }

    private function table(): string
    {
        $table = $this->config->get('laravel-ddd.audit.table', 'audit_log');

        return is_string($table) && $table !== '' ? $table : 'audit_log';
    }
}
