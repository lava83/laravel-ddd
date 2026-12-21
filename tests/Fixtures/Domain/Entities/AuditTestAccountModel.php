<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Lava83\LaravelDdd\Infrastructure\Models\Model;

/**
 * @extends Model<AuditTestAccount>
 */
final class AuditTestAccountModel extends Model
{
    public $incrementing = false;

    protected $table = 'audit_test_accounts';

    protected $keyType = 'string';

    protected $fillable = ['name', 'secret'];

    /**
     * @return HasMany<AuditTestNoteModel, $this>
     */
    public function notes(): HasMany
    {
        return $this->hasMany(AuditTestNoteModel::class, 'account_id');
    }
}
