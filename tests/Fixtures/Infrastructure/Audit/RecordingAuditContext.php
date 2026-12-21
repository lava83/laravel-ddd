<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Audit;

use Lava83\LaravelDdd\Infrastructure\Audit\AuditActor;
use Lava83\LaravelDdd\Infrastructure\Contracts\AuditContext;

/**
 * Context hook of the audit suites: a fixed actor and context, and a count of
 * how often the package asked for each.
 */
final class RecordingAuditContext implements AuditContext
{
    public int $actorCalls = 0;

    public int $contextCalls = 0;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        private readonly ?AuditActor $actor = null,
        private readonly array $context = [],
    ) {}

    public function actor(): ?AuditActor
    {
        $this->actorCalls++;

        return $this->actor;
    }

    public function context(): array
    {
        $this->contextCalls++;

        return $this->context;
    }
}
