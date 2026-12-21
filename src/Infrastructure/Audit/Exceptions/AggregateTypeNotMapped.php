<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Audit\Exceptions;

use LogicException;

final class AggregateTypeNotMapped extends LogicException
{
    public static function for(string $class): self
    {
        return new self(sprintf(
            'No audit alias is mapped for aggregate [%s]. Register one with AggregateTypeMap::map().',
            $class,
        ));
    }
}
