<?php

declare(strict_types=1);

use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Lava83\LaravelDdd\Infrastructure\Api\ApiClient;
use Lava83\LaravelDdd\Infrastructure\Api\ApiClientConfig;
use Lava83\LaravelDdd\Infrastructure\Api\Auth\StaticBearerAuthenticator;
use Lava83\LaravelDdd\Infrastructure\Api\Exceptions\Unavailable;
use Lava83\LaravelDdd\Infrastructure\Audit\AggregateTypeMap;
use Lava83\LaravelDdd\Infrastructure\Audit\AuditActor;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\AggregateTypeNotMapped;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\ValueNotAuditable;
use Lava83\LaravelDdd\Infrastructure\Contracts\AuditContext;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AggregateTestSubject;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\CounterTestSubject;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AggregateTestCreated;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AggregateTestRenamed;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Api\AuditedApiCounterTestRepository;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Api\AuditedApiTestRepository;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Audit\AuditLogTable;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Audit\RecordingAuditContext;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Mappers\AggregateTestMapper;

/**
 * API-backed repositories that implement AuditedRepository: the audit rows are
 * written locally after each successful command, without a transaction around
 * the remote call.
 */
beforeEach(function (): void {
    AuditLogTable::create();
    entity_mapper_resolver()->registerMapper(AggregateTestSubject::class, new AggregateTestMapper);
    AggregateTypeMap::map(['subject' => AggregateTestSubject::class, 'counter' => CounterTestSubject::class]);
});

function auditedApiClient(): ApiClient
{
    return new ApiClient(
        new ApiClientConfig('https://api.test', retryDelayMs: 0),
        new StaticBearerAuthenticator('token'),
    );
}

function auditedApiSubjects(): AuditedApiTestRepository
{
    return new AuditedApiTestRepository(auditedApiClient());
}

/**
 * Saves an aggregate with two events inside a caller's transaction on the
 * default connection. The first command succeeds, the second one fails, and the
 * exception rolls the caller back. Returns the audit rows on $connection as
 * they were when the second command was sent.
 *
 * @return list<array<string, mixed>>
 */
function rowsBeforeTheCallerRollsBack(?string $connection = null): array
{
    $subject = AggregateTestSubject::create('Alpha');
    $id = $subject->id()->value();
    $subject->rename('Beta');
    $calls = 0;
    $rows = [];
    Http::fake(function () use (&$calls, &$rows, $id, $connection) {
        if (++$calls === 1) {
            return Http::response(['data' => ['id' => $id, 'name' => 'Alpha', 'version' => 1]]);
        }

        $rows = AuditLogTable::rows($connection);

        return Http::response(['message' => 'down'], 503);
    });

    expect(fn () => DB::transaction(fn () => auditedApiSubjects()->save($subject)))->toThrow(Unavailable::class);

    return $rows;
}

describe('an audited API save', function (): void {
    it('writes one row per successful command and sets the version of the last response on each', function (): void {
        app()->instance(AuditContext::class, new RecordingAuditContext(new AuditActor('admin', 'a-7'), ['source' => 'http']));
        $subject = AggregateTestSubject::create('Alpha');
        $id = $subject->id()->value();
        $subject->rename('Beta');
        Http::fake(['*' => Http::response(['data' => ['id' => $id, 'name' => 'Beta', 'version' => 5]])]);

        auditedApiSubjects()->save($subject);

        $rows = AuditLogTable::rows();

        expect(array_column($rows, 'event_name'))->toBe(['test.aggregate.created', 'test.aggregate.renamed'])
            ->and(array_column($rows, 'payload'))->toBe([['name' => 'Alpha'], ['old_name' => 'Alpha', 'new_name' => 'Beta']])
            ->and(array_unique(array_column($rows, 'change_set_id')))->toHaveCount(1);

        foreach ($rows as $row) {
            expect($row)->toMatchArray([
                'aggregate_type' => 'subject',
                'aggregate_id' => $id,
                'aggregate_version' => 5,
                'operation' => 'command',
                'changes' => ['name' => ['old' => 'Alpha', 'new' => 'Beta']],
                'actor_type' => 'admin',
                'actor_id' => 'a-7',
                'context' => ['source' => 'http'],
            ]);
        }
    });

    it('writes each row right after its command, before the next one is sent', function (): void {
        $subject = AggregateTestSubject::create('Alpha');
        $id = $subject->id()->value();
        $subject->rename('Beta');
        $rowsBeforeCall = [];
        Http::fake(function () use (&$rowsBeforeCall, $id) {
            $rowsBeforeCall[] = DB::table('audit_log')->count();

            return Http::response(['data' => ['id' => $id, 'name' => 'Beta', 'version' => 2]]);
        });

        auditedApiSubjects()->save($subject);

        expect($rowsBeforeCall)->toBe([0, 1]);
    });

    it('writes the key the API assigned to an integer-keyed aggregate on its rows', function (): void {
        $counter = CounterTestSubject::create('One');
        Http::fake(['*' => Http::response(['data' => ['id' => 77, 'name' => 'One', 'version' => 1]])]);

        (new AuditedApiCounterTestRepository(auditedApiClient()))->save($counter);

        expect(AuditLogTable::rows()[0])->toMatchArray([
            'aggregate_type' => 'counter',
            'aggregate_id' => '77',
            'aggregate_version' => 1,
            'event_name' => 'test.counter.created',
        ]);
    });

    it('keeps the rows of the commands before a failing one and writes none for it or the commands after it', function (): void {
        $subject = AggregateTestSubject::create('Alpha');
        $id = $subject->id()->value();
        $subject->rename('Beta');
        $subject->rename('Gamma');
        Http::fakeSequence()
            ->push(['data' => ['id' => $id, 'name' => 'Alpha', 'version' => 1]])
            ->push(['message' => 'down'], 503)
            ->push(['data' => ['id' => $id, 'name' => 'Gamma', 'version' => 3]]);

        expect(fn () => auditedApiSubjects()->save($subject))->toThrow(Unavailable::class);

        expect(AuditLogTable::rows())->toHaveCount(1)
            ->and(AuditLogTable::rows()[0])->toMatchArray([
                'event_name' => 'test.aggregate.created',
                'aggregate_version' => null,
            ])
            ->and($subject->hasUncommittedEvents())->toBeTrue();
        Http::assertSentCount(2);
    });

    it('reports a failing audit write and goes on with the save', function (): void {
        Exceptions::fake();
        Event::fake([AggregateTestCreated::class]);
        Schema::drop('audit_log');
        $subject = AggregateTestSubject::create('Alpha');
        $id = $subject->id()->value();
        Http::fake(['*' => Http::response(['data' => ['id' => $id, 'name' => 'Alpha', 'version' => 1]])]);

        auditedApiSubjects()->save($subject);

        Exceptions::assertReported(QueryException::class);
        Event::assertDispatched(AggregateTestCreated::class);
        expect($subject->hasUncommittedEvents())->toBeFalse();
    });

    it('rolls a failing audit write back to its own savepoint, so the caller transaction goes on', function (): void {
        Exceptions::fake();
        $rolledBack = [];
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event) use (&$rolledBack): void {
            $rolledBack[] = $event->connection->transactionLevel();
        });
        Schema::create('caller_rows', fn ($table) => $table->string('name'));
        Schema::drop('audit_log');
        $subject = AggregateTestSubject::create('Alpha');
        $id = $subject->id()->value();
        Http::fake(['*' => Http::response(['data' => ['id' => $id, 'name' => 'Alpha', 'version' => 1]])]);

        DB::transaction(function () use ($subject): void {
            DB::table('caller_rows')->insert(['name' => 'before']);

            auditedApiSubjects()->save($subject);

            expect(DB::transactionLevel())->toBe(1);
            DB::table('caller_rows')->insert(['name' => 'after']);
        });

        Exceptions::assertReported(QueryException::class);
        expect($rolledBack)->toBe([1, 1])
            ->and(DB::table('caller_rows')->pluck('name')->all())->toBe(['before', 'after']);
    });

    it('writes its rows on the configured local connection', function (): void {
        config()->set('database.connections.audit_local', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        config()->set('laravel-ddd.audit.api_connection', 'audit_local');
        AuditLogTable::create('audit_local');
        $subject = AggregateTestSubject::create('Alpha');
        Http::fake(['*' => Http::response(['data' => ['id' => $subject->id()->value(), 'name' => 'Alpha', 'version' => 1]])]);

        auditedApiSubjects()->save($subject);

        expect(AuditLogTable::rows('audit_local'))->toHaveCount(1)
            ->and(AuditLogTable::rows())->toBe([]);
    });

    it('loses the rows of the commands that happened when the caller rolls back on the audit connection', function (): void {
        $rows = rowsBeforeTheCallerRollsBack();

        expect(array_column($rows, 'event_name'))->toBe(['test.aggregate.created'])
            ->and(AuditLogTable::rows())->toBe([]);
    });

    it('keeps the rows of the commands that happened through a rollback of the caller on an audit connection of its own', function (): void {
        config()->set('database.connections.audit_local', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        config()->set('laravel-ddd.audit.api_connection', 'audit_local');
        AuditLogTable::create('audit_local');

        $rows = rowsBeforeTheCallerRollsBack('audit_local');

        expect(array_column($rows, 'event_name'))->toBe(['test.aggregate.created'])
            ->and(AuditLogTable::rows('audit_local'))->toBe($rows);
    });

    it('throws for an aggregate without an alias before any command is sent', function (): void {
        AggregateTypeMap::map(['counter' => CounterTestSubject::class], merge: false);
        Http::fake();
        $subject = AggregateTestSubject::create('Alpha');

        expect(fn () => auditedApiSubjects()->save($subject))->toThrow(AggregateTypeNotMapped::class);
        Http::assertNothingSent();
    });

    it('throws for a payload value it cannot store before any command is sent', function (): void {
        Http::fake();
        $subject = AggregateTestSubject::create('Alpha');
        $subject->renameWithPrebuiltEvent('Beta', new AggregateTestRenamed($subject->id(), ['handle' => new stdClass]));

        expect(fn () => auditedApiSubjects()->save($subject))->toThrow(ValueNotAuditable::class);
        Http::assertNothingSent();
    });
});
