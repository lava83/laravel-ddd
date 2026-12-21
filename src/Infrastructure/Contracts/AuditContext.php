<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Contracts;

use Lava83\LaravelDdd\Infrastructure\Audit\AuditActor;

/**
 * Supplies what the Domain does not know: who made a change and in which
 * context. Bound by the consumer; the package binds a context that returns
 * nothing. Called once per change set, i.e. once per audited save or delete and
 * once per call of the AuditRecorder.
 */
interface AuditContext
{
    public function actor(): ?AuditActor;

    /**
     * Further context of the change, e.g. a correlation id, a request id or the
     * source (`http`, `queue`, `console`). Stored as JSON by the audit
     * serialization rule.
     *
     * @return array<string, mixed>
     */
    public function context(): array;
}
