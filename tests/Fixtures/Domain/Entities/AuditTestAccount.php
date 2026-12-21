<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities;

use Illuminate\Support\Collection;
use Lava83\LaravelDdd\Domain\Attributes\Sensitive;
use Lava83\LaravelDdd\Domain\Entities\Aggregate;
use Lava83\LaravelDdd\Infrastructure\Models\Model;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestAccountClosed;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestAccountOpened;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestAccountRenamed;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestSecretRotated;
use ReflectionException;

/**
 * Aggregate of the audit log suites: a sensitive property, and child entities
 * that the database keys on insert (AuditTestNote, integer ids assigned in the
 * repository's syncDependencies()).
 *
 * @extends Aggregate<AuditTestAccountModel, EntityTestId>
 */
final class AuditTestAccount extends Aggregate
{
    /**
     * @param  Collection<int, AuditTestNote>  $notes
     */
    public function __construct(
        protected readonly EntityTestId $id,
        protected string $name,
        #[Sensitive]
        protected string $secret,
        protected Collection $notes = new Collection,
    ) {
        parent::__construct();
    }

    public static function open(string $name, string $secret): self
    {
        $account = new self(EntityTestId::generate(), $name, $secret);

        $account->recordEvent(new AuditTestAccountOpened($account->id(), ['name' => $name]));

        return $account;
    }

    public static function fromState(Model $state): static
    {
        /** @var AuditTestAccountModel $state */
        $notes = $state->notes()->orderBy('id')->get()
            ->map(fn (AuditTestNoteModel $note): AuditTestNote => AuditTestNote::fromState($note))
            ->values();

        $account = new self(
            EntityTestId::fromString((string) $state->getAttribute('id')),
            (string) $state->getAttribute('name'),
            (string) $state->getAttribute('secret'),
            $notes,
        );

        $account->hydrate($state);

        return $account;
    }

    public function id(): EntityTestId
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function secret(): string
    {
        return $this->secret;
    }

    /**
     * @return Collection<int, AuditTestNote>
     */
    public function notes(): Collection
    {
        return $this->notes;
    }

    /**
     * @throws ReflectionException
     */
    public function rename(string $name): void
    {
        $this->updateAggregateRoot(['name' => $name], AuditTestAccountRenamed::class);
    }

    /**
     * @throws ReflectionException
     */
    public function renameSilently(string $name): void
    {
        $this->updateAggregateRoot(['name' => $name]);
    }

    /**
     * The event is built from the diff, so its payload carries old_secret and
     * new_secret.
     *
     * @throws ReflectionException
     */
    public function changeSecret(string $secret): void
    {
        $this->updateAggregateRoot(['secret' => $secret], AuditTestAccountRenamed::class);
    }

    /**
     * A pre-built event that names its own sensitive key (HasSensitiveData).
     *
     * @throws ReflectionException
     */
    public function rotateSecret(string $secret, string $token): void
    {
        $this->updateAggregateRoot(
            ['secret' => $secret],
            null,
            new AuditTestSecretRotated($this->id, ['token' => $token, 'reason' => 'rotation']),
        );
    }

    /**
     * @throws ReflectionException
     */
    public function addNote(AuditTestNote $note): void
    {
        $this->updateAggregateRoot(['notes' => $this->notes->concat([$note])->values()]);
    }

    public function close(): void
    {
        $this->recordEvent(new AuditTestAccountClosed($this->id));
    }
}
