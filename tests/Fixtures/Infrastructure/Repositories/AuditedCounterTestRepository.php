<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Repositories;

use Lava83\LaravelDdd\Infrastructure\Contracts\AuditedRepository;
use Lava83\LaravelDdd\Infrastructure\Repositories\Repository;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\CounterTestModel;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\CounterTestSubject;

/**
 * Audited counterpart of CounterTestRepository: an integer-keyed aggregate.
 *
 * @extends Repository<CounterTestModel, CounterTestSubject>
 */
final class AuditedCounterTestRepository extends Repository implements AuditedRepository
{
    /** @var class-string<CounterTestSubject> */
    protected ?string $entityClassName = CounterTestSubject::class;

    public function save(CounterTestSubject $counter): void
    {
        $this->saveEntity($counter);
    }
}
