<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Audit;

/**
 * Who made a change, as the audit log stores it (`actor_type`, `actor_id`).
 */
final readonly class AuditActor
{
    public function __construct(
        private string $type,
        private int|string $id,
    ) {}

    public function type(): string
    {
        return $this->type;
    }

    public function id(): int|string
    {
        return $this->id;
    }
}
