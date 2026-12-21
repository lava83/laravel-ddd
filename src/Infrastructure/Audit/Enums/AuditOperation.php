<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Audit\Enums;

/**
 * What happened to the aggregate's row; `recorded` is an event that was no
 * write of it. Further operations may follow in a minor release, so a match
 * over them needs a default arm.
 */
enum AuditOperation: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Command = 'command';
    case Recorded = 'recorded';
}
