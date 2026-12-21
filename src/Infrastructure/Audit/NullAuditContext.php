<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Audit;

use Lava83\LaravelDdd\Infrastructure\Contracts\AuditContext;

/**
 * The package default: no actor, no context.
 */
final readonly class NullAuditContext implements AuditContext
{
    public function actor(): ?AuditActor
    {
        return null;
    }

    public function context(): array
    {
        return [];
    }
}
