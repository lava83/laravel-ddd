<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Repositories;

use Lava83\LaravelDdd\Domain\Entities\Aggregate;
use Lava83\LaravelDdd\Infrastructure\Contracts\AuditedRepository;
use Lava83\LaravelDdd\Infrastructure\Models\Model;
use Lava83\LaravelDdd\Infrastructure\Repositories\Repository;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestAccount;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestAccountModel;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestNote;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestNoteModel;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\EntityTestId;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\ValueObjects\Identity\IntegerTestId;
use RuntimeException;

/**
 * Audited repository over AuditTestAccount. syncDependencies() inserts the new
 * notes and hands each its database key, as a consumer's child sync does; it
 * throws after that when $failInSync is set.
 *
 * @extends Repository<AuditTestAccountModel, AuditTestAccount>
 */
final class AuditTestAccountRepository extends Repository implements AuditedRepository
{
    /** @var class-string<AuditTestAccount> */
    protected ?string $entityClassName = AuditTestAccount::class;

    public bool $failInSync = false;

    public function find(EntityTestId $id): ?AuditTestAccount
    {
        $model = AuditTestAccountModel::query()->find($id->value());

        if ($model === null) {
            return null;
        }

        /** @var AuditTestAccount $account */
        $account = $this->entityMapper()->toEntity($model);

        return $account;
    }

    public function save(AuditTestAccount $account): void
    {
        $this->saveEntity($account);
    }

    public function remove(AuditTestAccount $account): void
    {
        $this->deleteEntity($account);
    }

    public function removeNote(AuditTestAccount $account, int $noteId): void
    {
        $this->deleteRelatedEntity($account, 'notes', $noteId);
    }

    /**
     * @param  AuditTestAccount  $aggregate
     * @param  AuditTestAccountModel  $model
     */
    protected function syncDependencies(Aggregate $aggregate, Model $model): void
    {
        $aggregate->notes()
            ->filter(fn (AuditTestNote $note): bool => $note->id()->value() === 0)
            ->each(function (AuditTestNote $note) use ($model): void {
                $row = AuditTestNoteModel::query()->create([
                    'account_id' => $model->getKey(),
                    'body' => $note->body(),
                    'pin' => $note->pin(),
                ]);

                $note->idFromPersistence(IntegerTestId::fromInt((int) $row->getKey()));
            });

        if ($this->failInSync) {
            throw new RuntimeException('syncDependencies failed');
        }
    }
}
