<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities;

use Lava83\LaravelDdd\Domain\Attributes\Sensitive;
use Lava83\LaravelDdd\Domain\Entities\Entity;
use Lava83\LaravelDdd\Infrastructure\Models\Model;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\ValueObjects\Identity\IntegerTestId;
use LogicException;

/**
 * Base of a child entity whose sensitive property is declared one class above
 * the concrete one.
 *
 * @extends Entity<AuditTestNoteModel, IntegerTestId>
 */
abstract class AuditTestInheritedNote extends Entity
{
    public function __construct(
        protected IntegerTestId $id,
        protected string $body,
        #[Sensitive]
        protected string $pin,
    ) {
        parent::__construct();
    }

    public static function fromState(Model $state): static
    {
        throw new LogicException('Never loaded: the audit suites build it in memory.');
    }

    public function id(): IntegerTestId
    {
        return $this->id;
    }
}
