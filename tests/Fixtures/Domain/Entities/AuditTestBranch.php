<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities;

use Lava83\LaravelDdd\Domain\Entities\Aggregate;
use Lava83\LaravelDdd\Infrastructure\Models\Model;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestBranchOpened;

/**
 * Second audited aggregate, stored on another connection than
 * AuditTestAccount (AuditTestBranchModel).
 *
 * @extends Aggregate<AuditTestBranchModel, EntityTestId>
 */
final class AuditTestBranch extends Aggregate
{
    public function __construct(
        protected readonly EntityTestId $id,
        protected string $name,
    ) {
        parent::__construct();
    }

    public static function open(string $name): self
    {
        $branch = new self(EntityTestId::generate(), $name);

        $branch->recordEvent(new AuditTestBranchOpened($branch->id(), ['name' => $name]));

        return $branch;
    }

    public static function fromState(Model $state): static
    {
        $branch = new self(
            EntityTestId::fromString((string) $state->getAttribute('id')),
            (string) $state->getAttribute('name'),
        );

        $branch->hydrate($state);

        return $branch;
    }

    public function id(): EntityTestId
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }
}
