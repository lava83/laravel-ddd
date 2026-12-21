<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Mappers;

use Lava83\LaravelDdd\Domain\Entities\Entity;
use Lava83\LaravelDdd\Infrastructure\Mappers\EntityMapper;
use Lava83\LaravelDdd\Infrastructure\Models\Model;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestAccount;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestAccountModel;

/**
 * @extends EntityMapper<AuditTestAccount, AuditTestAccountModel>
 */
final class AuditTestAccountMapper extends EntityMapper
{
    protected static ?string $modelClass = AuditTestAccountModel::class;

    public static function toEntity(Model $model, bool $deep = false): Entity
    {
        return AuditTestAccount::fromState($model);
    }

    public static function toModel(Entity $entity): Model
    {
        /** @var AuditTestAccount $entity */
        return self::findOrCreateModelFillData($entity, [
            'name' => $entity->name(),
            'secret' => $entity->secret(),
        ]);
    }
}
