<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities;

use Lava83\LaravelDdd\Infrastructure\Models\Model;

/**
 * @extends Model<AuditTestNote>
 */
final class AuditTestNoteModel extends Model
{
    protected $table = 'audit_test_notes';

    protected $fillable = ['account_id', 'body', 'pin'];
}
