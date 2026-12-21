<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities;

use Lava83\LaravelDdd\Infrastructure\Models\Model;

/**
 * On the connection `audit_branches`, which the audit suite sets up as a
 * second in-memory SQLite database next to the `testing` connection.
 *
 * @extends Model<AuditTestBranch>
 */
final class AuditTestBranchModel extends Model
{
    public $incrementing = false;

    protected $connection = 'audit_branches';

    protected $table = 'audit_test_branches';

    protected $keyType = 'string';

    protected $fillable = ['name'];
}
