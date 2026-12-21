<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lava83\LaravelDdd\Infrastructure\Audit\AggregateTypeMap;
use Lava83\LaravelDdd\Infrastructure\Audit\AuditLog;
use Lava83\LaravelDdd\Infrastructure\Audit\Enums\AuditOperation;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestAccount;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Audit\AuditLogTable;
use Ramsey\Uuid\Uuid;

beforeEach(function (): void {
    AggregateTypeMap::map(['account' => AuditTestAccount::class]);
});

describe('AuditLog::changeSet()', function (): void {
    it('opens a change set with a UUIDv7 id that every one of its rows carries', function (): void {
        $account = AuditTestAccount::open('Alpha', 's3cret');
        $account->close();

        $changeSet = app(AuditLog::class)->changeSet($account, DB::connection(), AuditOperation::Created);
        $rows = $changeSet->rows($account, AuditOperation::Created, $account->uncommittedEvents(), 1);

        expect(Uuid::fromString($changeSet->id())->getVersion())->toBe(7)
            ->and(array_column($rows, 'change_set_id'))->toBe([$changeSet->id(), $changeSet->id()]);
    });

    it('falls back to the table audit_log when none is configured', function (?string $table): void {
        AuditLogTable::create();
        config()->set('laravel-ddd.audit.table', $table);
        $account = AuditTestAccount::open('Alpha', 's3cret');

        $changeSet = app(AuditLog::class)->changeSet($account, DB::connection(), AuditOperation::Created);
        $changeSet->insert($changeSet->rows($account, AuditOperation::Created, new Collection, 1));

        expect(DB::table('audit_log')->count())->toBe(1);
    })->with(['empty' => [''], 'null' => [null]]);
});
