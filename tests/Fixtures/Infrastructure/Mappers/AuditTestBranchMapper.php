<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Mappers;

use Lava83\LaravelDdd\Domain\Entities\Entity;
use Lava83\LaravelDdd\Infrastructure\Mappers\EntityMapper;
use Lava83\LaravelDdd\Infrastructure\Models\Model;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestBranch;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestBranchModel;

/**
 * @extends EntityMapper<AuditTestBranch, AuditTestBranchModel>
 */
final class AuditTestBranchMapper extends EntityMapper
{
    protected static ?string $modelClass = AuditTestBranchModel::class;

    public static function toEntity(Model $model, bool $deep = false): Entity
    {
        return AuditTestBranch::fromState($model);
    }

    public static function toModel(Entity $entity): Model
    {
        /** @var AuditTestBranch $entity */
        return self::findOrCreateModelFillData($entity, ['name' => $entity->name()]);
    }
}
