<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities;

use Lava83\LaravelDdd\Domain\ValueObjects\Identity\Id;

/**
 * An identity whose JSON form differs from its value, so a test can tell
 * which of the two the audit log stores.
 */
final class AuditTestCodeId extends Id
{
    /**
     * @return array{code: int|string}
     */
    public function jsonSerialize(): array
    {
        return ['code' => (string) $this->value];
    }

    public function __toString(): string
    {
        return (string) $this->value;
    }
}
