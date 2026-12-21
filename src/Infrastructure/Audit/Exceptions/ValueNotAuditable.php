<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Audit\Exceptions;

use LogicException;

final class ValueNotAuditable extends LogicException
{
    public static function for(mixed $value): self
    {
        return new self(sprintf(
            'The audit log cannot store a value of type [%s]: it is no scalar, array, identity, entity, value object, enum, date, Arrayable or JsonSerializable.',
            get_debug_type($value),
        ));
    }
}
