<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Audit\Exceptions;

use Lava83\LaravelDdd\Domain\Entities\Aggregate;
use LogicException;

final class NotAnAggregate extends LogicException
{
    public static function for(string $class): self
    {
        return new self(sprintf(
            'The audit log records events of aggregates only: [%s] does not extend [%s].',
            $class,
            Aggregate::class,
        ));
    }
}
