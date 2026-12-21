<?php

declare(strict_types=1);

use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Lava83\LaravelDdd\Infrastructure\Audit\AggregateTypeMap;
use Lava83\LaravelDdd\Infrastructure\Audit\AuditActor;
use Lava83\LaravelDdd\Infrastructure\Audit\AuditRecorder;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\AggregateTypeNotMapped;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\NotAnAggregate;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\ValueNotAuditable;
use Lava83\LaravelDdd\Infrastructure\Contracts\AuditContext;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AggregateTestSubject;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestAccount;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestNote;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\EntityTestId;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestAccountClosed;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestAccountOpened;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestAccountRenamed;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestSecretRotated;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Audit\AuditLogTable;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Audit\RecordingAuditContext;

/**
 * No table of an aggregate exists here: the recorder neither loads nor saves one.
 */
beforeEach(function (): void {
    AuditLogTable::create();
    AggregateTypeMap::map(['account' => AuditTestAccount::class]);
});

describe('the rows of a recorded event', function (): void {
    it('takes identity, name, version, payload and time from the event and leaves aggregate version and changes null', function (): void {
        app()->instance(AuditContext::class, new RecordingAuditContext(new AuditActor('user', 42), ['source' => 'http']));
        $id = EntityTestId::generate();
        $event = new AuditTestAccountOpened($id, ['guard' => 'web'], 3);
        $occurredOn = $event->occurredOn()->format('Y-m-d H:i:s.u');
        $this->travel(5)->minutes();

        app(AuditRecorder::class)->record(AuditTestAccount::class, $event);

        $rows = AuditLogTable::rows();

        expect($rows)->toHaveCount(1)
            ->and($rows[0])->toMatchArray([
                'aggregate_type' => 'account',
                'aggregate_id' => $id->value(),
                'aggregate_version' => null,
                'operation' => 'recorded',
                'event_name' => 'test.audit.account.opened',
                'event_version' => 3,
                'payload' => ['guard' => 'web'],
                'changes' => null,
                'actor_type' => 'user',
                'actor_id' => '42',
                'context' => ['source' => 'http'],
                'occurred_on' => $occurredOn,
                'recorded_at' => now()->format('Y-m-d H:i:s.u'),
            ]);
    });

    it('writes one row per event, and the events of one call share a change set', function (): void {
        $first = new AuditTestAccountOpened(EntityTestId::generate());
        $second = new AuditTestAccountClosed(EntityTestId::generate());
        $recorder = app(AuditRecorder::class);

        $recorder->record(AuditTestAccount::class, $first, $second);
        $recorder->record(AuditTestAccount::class, $first);

        $rows = AuditLogTable::rows();

        expect(array_column($rows, 'event_name'))->toBe([
            'test.audit.account.opened',
            'test.audit.account.closed',
            'test.audit.account.opened',
        ])
            ->and(array_column($rows, 'aggregate_id'))->toBe([
                $first->aggregateId()->value(),
                $second->aggregateId()->value(),
                $first->aggregateId()->value(),
            ])
            ->and($rows[1]['change_set_id'])->toBe($rows[0]['change_set_id'])
            ->and($rows[2]['change_set_id'])->not->toBe($rows[0]['change_set_id']);
    });

    it('stores sensitive payload keys as the placeholder and leaves the events as they are', function (): void {
        $id = EntityTestId::generate();
        $named = new AuditTestSecretRotated($id, ['token' => 'tok-1', 'reason' => 'rotation']);
        $marked = new AuditTestAccountRenamed($id, ['old_secret' => 'a', 'new_secret' => 'b', 'new_name' => 'Beta']);

        app(AuditRecorder::class)->record(AuditTestAccount::class, $named, $marked);

        expect(array_column(AuditLogTable::rows(), 'payload'))->toBe([
            ['token' => '[redacted]', 'reason' => 'rotation'],
            ['old_secret' => '[redacted]', 'new_secret' => '[redacted]', 'new_name' => 'Beta'],
        ])
            ->and($named->eventData()->all())->toBe(['token' => 'tok-1', 'reason' => 'rotation'])
            ->and($marked->eventData()->all())->toBe(['old_secret' => 'a', 'new_secret' => 'b', 'new_name' => 'Beta']);
    });

    it('does not dispatch the event', function (): void {
        $dispatched = 0;
        Event::listen(AuditTestAccountClosed::class, function () use (&$dispatched): void {
            $dispatched++;
        });

        app(AuditRecorder::class)->record(AuditTestAccount::class, new AuditTestAccountClosed(EntityTestId::generate()));

        expect($dispatched)->toBe(0)
            ->and(AuditLogTable::rows())->toHaveCount(1);
    });
});

describe('the audit context of a recorded event', function (): void {
    it('is asked once per call, however many events the call has', function (): void {
        $context = new RecordingAuditContext;
        app()->instance(AuditContext::class, $context);
        $id = EntityTestId::generate();

        app(AuditRecorder::class)->record(AuditTestAccount::class, new AuditTestAccountOpened($id), new AuditTestAccountClosed($id));

        expect($context->actorCalls)->toBe(1)
            ->and($context->contextCalls)->toBe(1);
    });

    it('is the one bound at the time of the call, also for a recorder kept across calls', function (): void {
        $event = new AuditTestAccountClosed(EntityTestId::generate());
        app()->instance(AuditContext::class, new RecordingAuditContext(new AuditActor('user', 1), ['request_id' => 'req-1']));
        $recorder = app(AuditRecorder::class);
        $recorder->record(AuditTestAccount::class, $event);

        app()->instance(AuditContext::class, new RecordingAuditContext(new AuditActor('user', 2), ['request_id' => 'req-2']));
        $recorder->record(AuditTestAccount::class, $event);

        expect(array_column(AuditLogTable::rows(), 'actor_id'))->toBe(['1', '2'])
            ->and(array_column(AuditLogTable::rows(), 'context'))->toBe([['request_id' => 'req-1'], ['request_id' => 'req-2']]);
    });
});

describe('a call the recorder rejects', function (): void {
    it('throws for a class that is no aggregate, also when it is mapped', function (string $class, bool $mapped): void {
        if ($mapped) {
            AggregateTypeMap::map(['other' => $class]);
        }

        expect(fn () => app(AuditRecorder::class)->record($class, new AuditTestAccountClosed(EntityTestId::generate())))
            ->toThrow(NotAnAggregate::class, "[{$class}]")
            ->and(AuditLogTable::rows())->toBe([]);
    })->with([
        'a mapped plain class' => [stdClass::class, true],
        'a mapped entity that is no aggregate' => [AuditTestNote::class, true],
        'a class that is not mapped' => [stdClass::class, false],
    ]);

    it('throws for an aggregate without an alias', function (): void {
        expect(fn () => app(AuditRecorder::class)->record(AggregateTestSubject::class, new AuditTestAccountClosed(EntityTestId::generate())))
            ->toThrow(AggregateTypeNotMapped::class, AggregateTestSubject::class)
            ->and(AuditLogTable::rows())->toBe([]);
    });

    it('sends no insert when only the last of several events has a value it cannot store', function (): void {
        $id = EntityTestId::generate();
        DB::enableQueryLog();

        expect(fn () => app(AuditRecorder::class)->record(
            AuditTestAccount::class,
            new AuditTestAccountOpened($id),
            new AuditTestAccountRenamed($id, ['handle' => new stdClass]),
        ))
            ->toThrow(ValueNotAuditable::class, '[stdClass]')
            ->and(DB::getQueryLog())->toBe([])
            ->and(AuditLogTable::rows())->toBe([]);
    });
});

describe('the transaction of a recorded event', function (): void {
    it('is rolled back with the transaction of the caller', function (): void {
        $rowsInside = 0;

        $caller = function () use (&$rowsInside): void {
            app(AuditRecorder::class)->record(AuditTestAccount::class, new AuditTestAccountClosed(EntityTestId::generate()));
            $rowsInside = DB::table('audit_log')->count();

            throw new RuntimeException('caller fails');
        };

        expect(fn () => DB::transaction($caller))->toThrow(RuntimeException::class, 'caller fails');

        expect($rowsInside)->toBe(1)
            ->and(AuditLogTable::rows())->toBe([]);
    });

    it('is committed at once when the caller has none open', function (): void {
        app(AuditRecorder::class)->record(AuditTestAccount::class, new AuditTestAccountClosed(EntityTestId::generate()));

        expect(DB::transactionLevel())->toBe(0)
            ->and(AuditLogTable::rows())->toHaveCount(1);
    });
});

describe('a failing query of the audit context', function (): void {
    it('is rolled back to the savepoint of the recorder, so a caller with rescue() still commits its other writes', function (Closure $bind): void {
        Exceptions::fake();
        $rolledBack = [];
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event) use (&$rolledBack): void {
            $rolledBack[] = $event->connection->transactionLevel();
        });
        Schema::create('caller_rows', fn (Blueprint $table) => $table->string('name'));
        $bind();

        DB::transaction(function (): void {
            DB::table('caller_rows')->insert(['name' => 'before']);

            rescue(fn () => app(AuditRecorder::class)->record(AuditTestAccount::class, new AuditTestAccountClosed(EntityTestId::generate())));

            DB::table('caller_rows')->insert(['name' => 'after']);
        });

        Exceptions::assertReported(fn (QueryException $exception): bool => str_contains($exception->getSql(), 'missing_users'));
        expect($rolledBack)->toBe([1])
            ->and(DB::table('caller_rows')->pluck('name')->all())->toBe(['before', 'after'])
            ->and(AuditLogTable::rows())->toBe([]);
    })->with([
        'when it is asked for the actor' => [fn () => app()->instance(AuditContext::class, new class implements AuditContext
        {
            public function actor(): ?AuditActor
            {
                return new AuditActor('user', DB::table('missing_users')->count());
            }

            public function context(): array
            {
                return [];
            }
        })],
        'when it is resolved' => [fn () => app()->bind(AuditContext::class, function (): AuditContext {
            DB::table('missing_users')->count();

            return new RecordingAuditContext;
        })],
    ]);
});

describe('AuditRecorder::onConnection()', function (): void {
    beforeEach(function (): void {
        config()->set('database.connections.audit_other', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        AuditLogTable::create('audit_other');
    });

    it('writes on the given connection and leaves the original recorder on the default one', function (): void {
        $id = EntityTestId::generate();
        $recorder = app(AuditRecorder::class);

        $recorder->onConnection('audit_other')->record(AuditTestAccount::class, new AuditTestAccountOpened($id));
        $recorder->record(AuditTestAccount::class, new AuditTestAccountClosed($id));

        expect(array_column(AuditLogTable::rows('audit_other'), 'event_name'))->toBe(['test.audit.account.opened'])
            ->and(array_column(AuditLogTable::rows(), 'event_name'))->toBe(['test.audit.account.closed']);
    });

    it('opens its transaction on the given connection, so a rollback there takes the row with it', function (): void {
        $connection = DB::connection('audit_other');
        $connection->beginTransaction();
        app(AuditRecorder::class)->onConnection('audit_other')
            ->record(AuditTestAccount::class, new AuditTestAccountClosed(EntityTestId::generate()));
        $rowsInside = $connection->table('audit_log')->count();
        $connection->rollBack();

        expect($rowsInside)->toBe(1)
            ->and(AuditLogTable::rows('audit_other'))->toBe([]);
    });
});

describe('a failing write of a recorded event', function (): void {
    beforeEach(function (): void {
        Schema::drop('audit_log');
        Exceptions::fake();
    });

    it('throws and reports nothing itself', function (): void {
        expect(fn () => app(AuditRecorder::class)->record(AuditTestAccount::class, new AuditTestAccountClosed(EntityTestId::generate())))
            ->toThrow(QueryException::class);

        Exceptions::assertNothingReported();
    });

    it('is rolled back to a savepoint of its own, so a caller with rescue() still commits its other writes', function (): void {
        $rolledBack = [];
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event) use (&$rolledBack): void {
            $rolledBack[] = $event->connection->transactionLevel();
        });
        Schema::create('caller_rows', fn (Blueprint $table) => $table->string('name'));

        DB::transaction(function (): void {
            DB::table('caller_rows')->insert(['name' => 'before']);

            rescue(fn () => app(AuditRecorder::class)->record(AuditTestAccount::class, new AuditTestAccountClosed(EntityTestId::generate())));

            DB::table('caller_rows')->insert(['name' => 'after']);
        });

        Exceptions::assertReportedCount(1);
        expect($rolledBack)->toBe([1])
            ->and(DB::table('caller_rows')->pluck('name')->all())->toBe(['before', 'after']);
    });
});
