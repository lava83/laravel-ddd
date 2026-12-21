<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Domain\Events;

use Lava83\LaravelDdd\Domain\Contracts\HasSensitiveData;
use Lava83\LaravelDdd\Domain\Events\DomainEvent;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\EntityTestId;

/**
 * @extends DomainEvent<EntityTestId>
 */
final readonly class AuditTestSecretRotated extends DomainEvent implements HasSensitiveData
{
    public function eventName(): string
    {
        return 'test.audit.account.secret_rotated';
    }

    public function sensitiveKeys(): array
    {
        return ['token'];
    }
}
