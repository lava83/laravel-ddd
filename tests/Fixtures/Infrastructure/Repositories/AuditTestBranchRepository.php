<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Repositories;

use Lava83\LaravelDdd\Infrastructure\Contracts\AuditedRepository;
use Lava83\LaravelDdd\Infrastructure\Repositories\Repository;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestBranch;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestBranchModel;

/**
 * @extends Repository<AuditTestBranchModel, AuditTestBranch>
 */
final class AuditTestBranchRepository extends Repository implements AuditedRepository
{
    /** @var class-string<AuditTestBranch> */
    protected ?string $entityClassName = AuditTestBranch::class;

    public function save(AuditTestBranch $branch): void
    {
        $this->saveEntity($branch);
    }
}
