<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities;

/**
 * A pure enum: no value the audit log could store.
 */
enum AuditTestUnbackedState
{
    case Open;
}
