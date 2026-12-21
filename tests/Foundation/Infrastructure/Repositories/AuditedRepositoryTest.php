<?php

declare(strict_types=1);

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Lava83\LaravelDdd\Infrastructure\Audit\AggregateTypeMap;
use Lava83\LaravelDdd\Infrastructure\Audit\AuditActor;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\AggregateTypeNotMapped;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\ValueNotAuditable;
use Lava83\LaravelDdd\Infrastructure\Contracts\AuditContext;
use Lava83\LaravelDdd\Infrastructure\Contracts\AuditedRepository;
use Lava83\LaravelDdd\Infrastructure\Exceptions\CantDeleteRelatedModel;
use Lava83\LaravelDdd\Infrastructure\Exceptions\ConcurrencyException;
use Lava83\LaravelDdd\Infrastructure\Repositories\Repository;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AggregateTestModel;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AggregateTestSubject;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestAccount;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestAccountModel;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestBranch;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestBranchModel;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestNote;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\CounterTestModel;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\CounterTestSubject;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\EntityTestId;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AggregateTestRenamed;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestAccountRenamed;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestBranchOpened;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestSecretRotated;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Audit\AuditLogTable;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Audit\RecordingAuditContext;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Mappers\AggregateTestMapper;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Mappers\AuditTestAccountMapper;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Mappers\AuditTestBranchMapper;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Mappers\CounterTestMapper;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Repositories\AggregateTestRepository;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Repositories\AuditedCounterTestRepository;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Repositories\AuditTestAccountRepository;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Repositories\AuditTestBranchRepository;

/**
 * Database-backed repositories that implement AuditedRepository. Schema per
 * test on the in-memory `testing` connection; the audit table comes from the
 * package's migration stub.
 */
beforeEach(function (): void {
    Schema::create('audit_test_accounts', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->string('secret');
        $table->unsignedInteger('version')->default(1);
        $table->timestamps();
    });

    Schema::create('audit_test_notes', function (Blueprint $table): void {
        $table->id();
        $table->uuid('account_id');
        $table->string('body');
        $table->string('pin');
        $table->unsignedInteger('version')->default(1);
        $table->timestamps();
    });

    Schema::create('aggregate_test_subjects', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->unsignedInteger('version')->default(1);
        $table->timestamps();
    });

    Schema::create('counter_test_subjects', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->unsignedInteger('version')->default(1);
        $table->timestamps();
        $table->softDeletes();
    });

    AuditLogTable::create();

    entity_mapper_resolver()->registerMapper(AuditTestAccount::class, new AuditTestAccountMapper);
    entity_mapper_resolver()->registerMapper(AggregateTestSubject::class, new AggregateTestMapper);
    entity_mapper_resolver()->registerMapper(CounterTestSubject::class, new CounterTestMapper);

    AggregateTypeMap::map([
        'account' => AuditTestAccount::class,
        'subject' => AggregateTestSubject::class,
        'counter' => CounterTestSubject::class,
    ]);
});

function auditedAccounts(): AuditTestAccountRepository
{
    return new AuditTestAccountRepository;
}

/**
 * An account saved and audited once, with the audit rows of that save removed,
 * so a test sees only the rows of its own save.
 */
function storedAuditAccount(string $name = 'Alpha', string $secret = 's3cret'): AuditTestAccount
{
    $account = AuditTestAccount::open($name, $secret);
    auditedAccounts()->save($account);

    DB::table('audit_log')->delete();

    return $account;
}

/**
 * An audited repository over AggregateTestSubject, whose `members` collection
 * can carry any value.
 *
 * @return Repository<AggregateTestModel, AggregateTestSubject>
 */
function auditedSubjects(): Repository
{
    return new class extends Repository implements AuditedRepository
    {
        protected ?string $entityClassName = AggregateTestSubject::class;

        public function save(AggregateTestSubject $subject): void
        {
            $this->saveEntity($subject);
        }
    };
}

describe('an audited save', function (): void {
    it('writes one row per event, each with payload, state change, version, change set, actor and context', function (): void {
        $context = new RecordingAuditContext(
            new AuditActor('user', 42),
            ['request_id' => 'req-1', 'tenant' => EntityTestId::fromString('01890a5d-ac96-774b-bcce-b302099a8057')],
        );
        app()->instance(AuditContext::class, $context);
        $account = storedAuditAccount('Alpha');

        $account->rename('Beta');
        $account->rename('Gamma');
        auditedAccounts()->save($account);

        $rows = AuditLogTable::rows();

        expect($rows)->toHaveCount(2)
            ->and(array_column($rows, 'event_name'))->toBe(['test.audit.account.renamed', 'test.audit.account.renamed'])
            ->and(array_column($rows, 'payload'))->toBe([
                ['old_name' => 'Alpha', 'new_name' => 'Beta'],
                ['old_name' => 'Beta', 'new_name' => 'Gamma'],
            ])
            ->and(array_unique(array_column($rows, 'change_set_id')))->toHaveCount(1)
            ->and($rows[0]['change_set_id'])->not->toBe($rows[0]['id']);

        foreach ($rows as $row) {
            expect($row)->toMatchArray([
                'aggregate_type' => 'account',
                'aggregate_id' => $account->id()->value(),
                'aggregate_version' => 2,
                'operation' => 'updated',
                'event_version' => 1,
                'changes' => ['name' => ['old' => 'Alpha', 'new' => 'Gamma']],
                'actor_type' => 'user',
                'actor_id' => '42',
                'context' => ['request_id' => 'req-1', 'tenant' => '01890a5d-ac96-774b-bcce-b302099a8057'],
            ]);
        }
    });

    it('asks the context hook once per change set, not once per row', function (): void {
        $account = storedAuditAccount();
        $context = new RecordingAuditContext;
        app()->instance(AuditContext::class, $context);

        $account->rename('Beta');
        $account->rename('Gamma');
        auditedAccounts()->save($account);

        expect(AuditLogTable::rows())->toHaveCount(2)
            ->and($context->actorCalls)->toBe(1)
            ->and($context->contextCalls)->toBe(1);
    });

    it('writes no actor and no context without a context hook of the consumer', function (): void {
        $account = storedAuditAccount();

        $account->rename('Beta');
        auditedAccounts()->save($account);

        expect(AuditLogTable::rows()[0])->toMatchArray(['actor_type' => null, 'actor_id' => null, 'context' => null]);
    });

    it('records a creation with its event and the initial state as the change', function (): void {
        $account = AuditTestAccount::open('Alpha', 's3cret');

        auditedAccounts()->save($account);

        expect(AuditLogTable::rows())->toHaveCount(1)
            ->and(AuditLogTable::rows()[0])->toMatchArray([
                'aggregate_id' => $account->id()->value(),
                'aggregate_version' => 1,
                'operation' => 'created',
                'event_name' => 'test.audit.account.opened',
                'payload' => ['name' => 'Alpha'],
                'changes' => [
                    'name' => ['old' => null, 'new' => 'Alpha'],
                    'secret' => ['old' => null, 'new' => '[redacted]'],
                    'notes' => ['old' => null, 'new' => []],
                ],
            ]);
    });

    it('records a creation without an event as one row without an event name', function (): void {
        $account = new AuditTestAccount(EntityTestId::generate(), 'Alpha', 's3cret');

        auditedAccounts()->save($account);

        expect(AuditLogTable::rows())->toHaveCount(1)
            ->and(AuditLogTable::rows()[0])->toMatchArray(['operation' => 'created', 'event_name' => null, 'event_version' => null, 'payload' => null]);
    });

    it('writes one row without an event name for a state change without an event', function (): void {
        $account = storedAuditAccount('Alpha');

        $account->renameSilently('Beta');
        auditedAccounts()->save($account);

        expect(AuditLogTable::rows())->toHaveCount(1)
            ->and(AuditLogTable::rows()[0])->toMatchArray([
                'operation' => 'updated',
                'event_name' => null,
                'event_version' => null,
                'payload' => null,
                'changes' => ['name' => ['old' => 'Alpha', 'new' => 'Beta']],
                'aggregate_version' => 2,
            ]);
    });

    it('writes a row without a state change for an event that changed nothing', function (): void {
        $account = storedAuditAccount();

        $account->close();
        auditedAccounts()->save($account);

        expect(AuditLogTable::rows())->toHaveCount(1)
            ->and(AuditLogTable::rows()[0])->toMatchArray([
                'operation' => 'updated',
                'event_name' => 'test.audit.account.closed',
                'payload' => [],
                'changes' => null,
                'aggregate_version' => 1,
            ]);
    });

    it('writes nothing for a clean save without events', function (): void {
        $account = storedAuditAccount();

        auditedAccounts()->save($account);

        expect(AuditLogTable::rows())->toBe([]);
    });

    it('takes occurred_on from the event, or the time of the save without one, and recorded_at from the write', function (): void {
        $this->travelTo('2026-03-01 10:00:00');
        $account = storedAuditAccount('Alpha');
        $account->rename('Beta');

        $this->travelTo('2026-03-01 10:05:00');
        auditedAccounts()->save($account);

        $account->renameSilently('Gamma');
        $this->travelTo('2026-03-01 10:10:00');
        auditedAccounts()->save($account);

        $rows = AuditLogTable::rows();

        expect($rows[0]['occurred_on'])->toStartWith('2026-03-01 10:00:00')
            ->and($rows[0]['recorded_at'])->toStartWith('2026-03-01 10:05:00')
            ->and($rows[1]['occurred_on'])->toStartWith('2026-03-01 10:10:00')
            ->and($rows[1]['recorded_at'])->toStartWith('2026-03-01 10:10:00');
    });
});

describe('the transaction of an audited write', function (): void {
    it('opens a transaction on the model connection and commits aggregate and audit rows together', function (): void {
        $begun = [];
        $committed = [];
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use (&$begun): void {
            $begun[] = $event->connectionName;
        });
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$committed): void {
            $committed[] = $event->connectionName;
        });
        $account = AuditTestAccount::open('Alpha', 's3cret');

        auditedAccounts()->save($account);

        expect($begun)->toBe(['testing'])
            ->and($committed)->toBe(['testing'])
            ->and(DB::transactionLevel())->toBe(0)
            ->and(AuditTestAccountModel::query()->count())->toBe(1)
            ->and(AuditLogTable::rows())->toHaveCount(1);
    });

    it('leaves no audit row when the caller rolls its transaction back', function (): void {
        $account = AuditTestAccount::open('Alpha', 's3cret');

        try {
            DB::transaction(function () use ($account): void {
                auditedAccounts()->save($account);

                throw new RuntimeException('caller failed');
            });
        } catch (RuntimeException) {
        }

        expect(AuditTestAccountModel::query()->count())->toBe(0)
            ->and(AuditLogTable::rows())->toBe([]);
    });

    it('rolls its own transaction back and leaves no audit row when syncDependencies() throws', function (): void {
        $repository = auditedAccounts();
        $repository->failInSync = true;
        $account = AuditTestAccount::open('Alpha', 's3cret');

        expect(fn () => $repository->save($account))->toThrow(RuntimeException::class, 'syncDependencies failed')
            ->and(AuditTestAccountModel::query()->count())->toBe(0)
            ->and(AuditLogTable::rows())->toBe([]);
    });

    it('leaves no audit row of a writer that loses to a concurrent one', function (): void {
        $account = storedAuditAccount('Alpha');
        $stale = auditedAccounts()->find($account->id());

        $account->rename('Beta');
        auditedAccounts()->save($account);
        $stale->rename('Gamma');

        expect(fn () => auditedAccounts()->save($stale))->toThrow(ConcurrencyException::class)
            ->and(array_column(AuditLogTable::rows(), 'payload'))->toBe([['old_name' => 'Alpha', 'new_name' => 'Beta']]);
    });
});

describe('keys the database assigns', function (): void {
    it('writes the key the database assigned to an integer-keyed aggregate', function (): void {
        $counter = CounterTestSubject::create('One');

        (new AuditedCounterTestRepository)->save($counter);

        $id = (string) CounterTestModel::query()->value('id');

        expect($id)->not->toBe('0')
            ->and(AuditLogTable::rows()[0])->toMatchArray([
                'aggregate_type' => 'counter',
                'aggregate_id' => $id,
                'event_name' => 'test.counter.created',
            ]);
    });

    it('stores a child entity with the key it got during the save and its redacted domain state', function (): void {
        $account = storedAuditAccount();

        $account->addNote(AuditTestNote::write('call back', '1234'));
        auditedAccounts()->save($account);

        $noteId = $account->notes()->first()->id()->value();

        expect($noteId)->toBeGreaterThan(0)
            ->and(AuditLogTable::rows()[0]['changes'])->toBe([
                'notes' => [
                    'old' => [],
                    'new' => [['id' => $noteId, 'state' => ['body' => 'call back', 'pin' => '[redacted]']]],
                ],
            ]);
    });
});

describe('redaction', function (): void {
    it('stores the old and new value of a sensitive property as the placeholder, in the change and in the payload', function (): void {
        $dispatched = [];
        Event::listen(AuditTestAccountRenamed::class, function (AuditTestAccountRenamed $event) use (&$dispatched): void {
            $dispatched[] = $event->eventData()->all();
        });
        $account = storedAuditAccount('Alpha', 'old-secret');

        $account->changeSecret('new-secret');
        auditedAccounts()->save($account);

        expect(AuditLogTable::rows()[0])->toMatchArray([
            'payload' => ['old_secret' => '[redacted]', 'new_secret' => '[redacted]'],
            'changes' => ['secret' => ['old' => '[redacted]', 'new' => '[redacted]']],
        ])
            ->and($dispatched)->toBe([['old_secret' => 'old-secret', 'new_secret' => 'new-secret']]);
    });

    it('stores the payload keys an event names as sensitive as the placeholder and dispatches them in full', function (): void {
        $dispatched = [];
        Event::listen(AuditTestSecretRotated::class, function (AuditTestSecretRotated $event) use (&$dispatched): void {
            $dispatched[] = $event->eventData()->all();
        });
        $account = storedAuditAccount();

        $account->rotateSecret('new-secret', 'tok-123');
        auditedAccounts()->save($account);

        expect(AuditLogTable::rows()[0]['payload'])->toBe(['token' => '[redacted]', 'reason' => 'rotation'])
            ->and($dispatched)->toBe([['token' => 'tok-123', 'reason' => 'rotation']]);
    });
});

describe('values and types the audit log cannot store', function (): void {
    it('throws for a state value the serialization rule cannot store, before the aggregate is written', function (): void {
        $subject = AggregateTestSubject::create('Alpha');
        auditedSubjects()->save($subject);
        DB::table('audit_log')->delete();

        /** @phpstan-ignore argument.type */
        $subject->syncMembers(new Collection([new stdClass]));
        $subject->renameSilently('Beta');

        expect(fn () => auditedSubjects()->save($subject))->toThrow(ValueNotAuditable::class, 'stdClass')
            ->and(AggregateTestModel::query()->value('name'))->toBe('Alpha')
            ->and(AuditLogTable::rows())->toBe([])
            ->and($subject->isDirty())->toBeTrue()
            ->and($subject->persistedVersion())->toBe(1);
    });

    it('throws for a payload value the serialization rule cannot store and rolls the write back', function (): void {
        $subject = AggregateTestSubject::create('Alpha');
        auditedSubjects()->save($subject);
        DB::table('audit_log')->delete();

        $subject->renameWithPrebuiltEvent('Beta', new AggregateTestRenamed($subject->id(), ['handle' => new stdClass]));

        expect(fn () => auditedSubjects()->save($subject))->toThrow(ValueNotAuditable::class, 'stdClass')
            ->and(AggregateTestModel::query()->value('name'))->toBe('Alpha')
            ->and(AuditLogTable::rows())->toBe([]);
    });

    it('throws for an audited aggregate without an alias, before anything is written', function (): void {
        AggregateTypeMap::map(['subject' => AggregateTestSubject::class], merge: false);
        $account = AuditTestAccount::open('Alpha', 's3cret');

        expect(fn () => auditedAccounts()->save($account))->toThrow(AggregateTypeNotMapped::class, AuditTestAccount::class)
            ->and(AuditTestAccountModel::query()->count())->toBe(0)
            ->and(AuditLogTable::rows())->toBe([]);
    });
});

describe('an audited delete', function (): void {
    it('records a delete without an event as one row without an event name', function (): void {
        $account = storedAuditAccount();

        auditedAccounts()->remove($account);

        expect(AuditTestAccountModel::query()->count())->toBe(0)
            ->and(AuditLogTable::rows())->toHaveCount(1)
            ->and(AuditLogTable::rows()[0])->toMatchArray([
                'operation' => 'deleted',
                'event_name' => null,
                'payload' => null,
                'changes' => null,
                'aggregate_id' => $account->id()->value(),
                'aggregate_version' => 1,
            ]);
    });

    it('records a delete with its event', function (): void {
        $account = storedAuditAccount();

        $account->close();
        auditedAccounts()->remove($account);

        expect(AuditLogTable::rows())->toHaveCount(1)
            ->and(AuditLogTable::rows()[0])->toMatchArray(['operation' => 'deleted', 'event_name' => 'test.audit.account.closed']);
    });

    it('leaves no audit row when the caller rolls the delete back', function (): void {
        $account = storedAuditAccount();

        try {
            DB::transaction(function () use ($account): void {
                auditedAccounts()->remove($account);

                throw new RuntimeException('caller failed');
            });
        } catch (RuntimeException) {
        }

        expect(AuditTestAccountModel::query()->count())->toBe(1)
            ->and(AuditLogTable::rows())->toBe([]);
    });

    it('records the delete of a related row as an update of the aggregate', function (): void {
        $account = storedAuditAccount();
        $account->addNote(AuditTestNote::write('call back', '1234'));
        auditedAccounts()->save($account);
        DB::table('audit_log')->delete();
        $noteId = $account->notes()->first()->id()->value();

        auditedAccounts()->removeNote($account, $noteId);

        expect(DB::table('audit_test_notes')->count())->toBe(0)
            ->and(AuditLogTable::rows())->toHaveCount(1)
            ->and(AuditLogTable::rows()[0])->toMatchArray([
                'operation' => 'updated',
                'event_name' => null,
                'changes' => ['notes' => ['old' => $noteId, 'new' => null]],
            ]);
    });
});

describe('an audited delete of a related row that is not there', function (): void {
    it('throws and leaves no audit row', function (): void {
        $account = storedAuditAccount();

        expect(fn () => auditedAccounts()->removeNote($account, 999))->toThrow(CantDeleteRelatedModel::class)
            ->and(AuditLogTable::rows())->toBe([]);
    });
});

describe('connections', function (): void {
    beforeEach(function (): void {
        config()->set('database.connections.audit_branches', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        Schema::connection('audit_branches')->create('audit_test_branches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
        AuditLogTable::create('audit_branches');
        entity_mapper_resolver()->registerMapper(AuditTestBranch::class, new AuditTestBranchMapper);
        AggregateTypeMap::map(['branch' => AuditTestBranch::class]);
    });

    it('writes the audit rows of each model on its own connection', function (): void {
        auditedAccounts()->save(AuditTestAccount::open('Alpha', 's3cret'));
        (new AuditTestBranchRepository)->save(AuditTestBranch::open('North'));

        expect(array_column(AuditLogTable::rows(), 'aggregate_type'))->toBe(['account'])
            ->and(array_column(AuditLogTable::rows('audit_branches'), 'aggregate_type'))->toBe(['branch'])
            ->and(AuditTestBranchModel::query()->count())->toBe(1);
    });

    it('commits and dispatches on its own when the caller has a transaction on another connection open', function (): void {
        $order = [];
        Event::listen(AuditTestBranchOpened::class, function () use (&$order): void {
            $order[] = 'event';
        });

        try {
            DB::transaction(function () use (&$order): void {
                auditedAccounts()->save(AuditTestAccount::open('Alpha', 's3cret'));
                (new AuditTestBranchRepository)->save(AuditTestBranch::open('North'));
                $order[] = 'caller goes on';

                throw new RuntimeException('The caller fails.');
            });
        } catch (RuntimeException) {
            $order[] = 'caller rolled back';
        }

        expect($order)->toBe(['event', 'caller goes on', 'caller rolled back'])
            ->and(AuditLogTable::rows())->toBe([])
            ->and(AuditTestBranchModel::query()->count())->toBe(1)
            ->and(array_column(AuditLogTable::rows('audit_branches'), 'event_name'))->toBe(['test.audit.branch.opened']);
    });
});

describe('the configured audit table', function (): void {
    it('is the one the migration creates, an audited save writes to and the rollback of the migration drops', function (?string $configured, string $expected): void {
        AuditLogTable::migration()->down();
        $before = Schema::getTableListing(schemaQualified: false);
        config()->set('laravel-ddd.audit.table', $configured);

        AuditLogTable::create();
        $created = array_values(array_diff(Schema::getTableListing(schemaQualified: false), $before));
        auditedAccounts()->save(AuditTestAccount::open('Alpha', 's3cret'));

        expect($created)->toBe([$expected])
            ->and(DB::table($expected)->pluck('event_name')->all())->toBe(['test.audit.account.opened']);

        AuditLogTable::migration()->down();

        expect(Schema::getTableListing(schemaQualified: false))->toBe($before);
    })->with([
        'a longer name' => ['domain_audit_log', 'domain_audit_log'],
        'null' => [null, 'audit_log'],
        'empty' => ['', 'audit_log'],
    ]);
});

describe('a repository that is not audited', function (): void {
    it('issues the same queries as before and opens no transaction', function (): void {
        $begun = 0;
        Event::listen(TransactionBeginning::class, function () use (&$begun): void {
            $begun++;
        });
        $subject = AggregateTestSubject::create('Alpha');
        $repository = new AggregateTestRepository;

        DB::enableQueryLog();
        $repository->save($subject);
        $subject->rename('Beta');
        $repository->save($subject);
        $repository->remove($subject);
        $queries = array_column(DB::getQueryLog(), 'query');

        expect($queries)->toBe([
            'select * from "aggregate_test_subjects" where "aggregate_test_subjects"."id" = ? limit 1',
            'insert into "aggregate_test_subjects" ("id", "version", "created_at", "updated_at", "name") values (?, ?, ?, ?, ?)',
            'select * from "aggregate_test_subjects" where "aggregate_test_subjects"."id" = ? limit 1',
            'select * from "aggregate_test_subjects" where "id" = ? limit 1',
            'update "aggregate_test_subjects" set "name" = ?, "version" = ?, "updated_at" = ? where "aggregate_test_subjects"."id" = ? and "version" = ?',
            'select * from "aggregate_test_subjects" where "aggregate_test_subjects"."id" = ? limit 1',
            'select * from "aggregate_test_subjects" where "id" = ? limit 1',
            'delete from "aggregate_test_subjects" where "id" = ?',
        ])
            ->and($begun)->toBe(0)
            ->and(AuditLogTable::rows())->toBe([]);
    });

    it('deletes a related row without a transaction of its own and without an audit row', function (): void {
        $account = storedAuditAccount();
        $account->addNote(AuditTestNote::write('call back', '1234'));
        auditedAccounts()->save($account);
        DB::table('audit_log')->delete();
        $begun = 0;
        Event::listen(TransactionBeginning::class, function () use (&$begun): void {
            $begun++;
        });
        $repository = new class extends Repository
        {
            protected ?string $entityClassName = AuditTestAccount::class;

            public function removeNote(AuditTestAccount $account, int $noteId): void
            {
                $this->deleteRelatedEntity($account, 'notes', $noteId);
            }
        };

        $repository->removeNote($account, $account->notes()->first()->id()->value());

        expect(DB::table('audit_test_notes')->count())->toBe(0)
            ->and($begun)->toBe(0)
            ->and(AuditLogTable::rows())->toBe([]);
    });
});
