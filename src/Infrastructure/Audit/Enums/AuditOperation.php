<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Audit\Enums;

enum AuditOperation: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Command = 'command';
}
