<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Domain\Events;

use Lava83\LaravelDdd\Domain\Events\DomainEvent;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\EntityTestId;

/**
 * @extends DomainEvent<EntityTestId>
 */
final readonly class AuditTestAccountRenamed extends DomainEvent
{
    public function eventName(): string
    {
        return 'test.audit.account.renamed';
    }
}
