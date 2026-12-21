<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities;

use Lava83\LaravelDdd\Domain\Attributes\Sensitive;
use Lava83\LaravelDdd\Domain\Entities\Entity;
use Lava83\LaravelDdd\Infrastructure\Models\Model;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\ValueObjects\Identity\IntegerTestId;

/**
 * Child entity of AuditTestAccount with a database-assigned key: `id` is not
 * readonly, idFromPersistence() rewrites it once the row is inserted.
 *
 * @extends Entity<AuditTestNoteModel, IntegerTestId>
 */
final class AuditTestNote extends Entity
{
    public function __construct(
        protected IntegerTestId $id,
        protected string $body,
        #[Sensitive]
        protected string $pin,
    ) {
        parent::__construct();
    }

    public static function write(string $body, string $pin): self
    {
        return new self(IntegerTestId::new(), $body, $pin);
    }

    public static function fromState(Model $state): static
    {
        $note = new self(
            IntegerTestId::fromInt((int) $state->getAttribute('id')),
            (string) $state->getAttribute('body'),
            (string) $state->getAttribute('pin'),
        );

        $note->hydrate($state);

        return $note;
    }

    public function id(): IntegerTestId
    {
        return $this->id;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function pin(): string
    {
        return $this->pin;
    }
}
