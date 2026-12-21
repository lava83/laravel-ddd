<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Lava83\LaravelDdd\Infrastructure\Audit\AggregateTypeMap;
use Lava83\LaravelDdd\Infrastructure\Audit\NullAuditContext;
use Lava83\LaravelDdd\Infrastructure\Contracts\AuditContext;
use Lava83\LaravelDdd\LaravelDddServiceProvider;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Audit\AuditLogTable;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Audit\RecordingAuditContext;

describe('audit bindings', function (): void {
    it('binds a context hook that supplies no actor and no context', function (): void {
        $context = app(AuditContext::class);

        expect($context)->toBeInstanceOf(NullAuditContext::class)
            ->and($context->actor())->toBeNull()
            ->and($context->context())->toBe([]);
    });

    it('keeps a context hook the consumer bound before the package registers', function (): void {
        app()->bind(AuditContext::class, RecordingAuditContext::class);

        (new LaravelDddServiceProvider(app()))->register();

        expect(app(AuditContext::class))->toBeInstanceOf(RecordingAuditContext::class);
    });

    it('resolves a new context hook for every change set', function (): void {
        expect(app(AuditContext::class))->not->toBe(app(AuditContext::class));
    });

    it('holds one aggregate type map per application', function (): void {
        expect(app(AggregateTypeMap::class))->toBe(app(AggregateTypeMap::class));
    });

    it('configures the audit table and the local connection of API-backed repositories', function (): void {
        expect(config('laravel-ddd.audit.table'))->toBe('audit_log')
            ->and(config('laravel-ddd.audit.api_connection'))->toBeNull();
    });
});

/**
 * @return list<string> the names of the table's indexes, without the primary key
 */
function auditIndexNames(string $table): array
{
    return collect(Schema::getIndexes($table))->where('primary', false)->pluck('name')->values()->all();
}

/**
 * @return list<string> the index names of a table whose own name cannot be used in them
 */
function hashedAuditIndexNames(string $table): array
{
    return array_map(
        fn (string $suffix): string => 'audit_'.md5($table)."_{$suffix}_index",
        ['aggregate', 'change_set_id', 'occurred_on'],
    );
}

describe('audit log migration', function (): void {
    it('is publishable under the tag ddd-migrations', function (): void {
        $paths = ServiceProvider::pathsToPublish(LaravelDddServiceProvider::class, 'ddd-migrations');

        expect(array_map(basename(...), array_keys($paths)))->toBe(['create_audit_log_table.php.stub'])
            ->and(array_values($paths)[0])->toEndWith('_create_audit_log_table.php');
    });

    it('creates the audit table with its columns and indexes, and drops it again', function (): void {
        AuditLogTable::create();

        expect(Schema::getColumnListing('audit_log'))->toBe([
            'id', 'change_set_id', 'aggregate_type', 'aggregate_id', 'aggregate_version', 'operation',
            'event_name', 'event_version', 'payload', 'changes', 'actor_type', 'actor_id', 'context',
            'occurred_on', 'recorded_at',
        ])
            ->and(collect(Schema::getIndexes('audit_log'))->pluck('columns')->sort()->values()->all())->toEqualCanonicalizing([
                ['id'],
                ['aggregate_type', 'aggregate_id', 'aggregate_version'],
                ['change_set_id'],
                ['occurred_on'],
            ]);

        AuditLogTable::migration()->down();

        expect(Schema::hasTable('audit_log'))->toBeFalse();
    });

    it('names the table after the configuration', function (): void {
        config()->set('laravel-ddd.audit.table', 'domain_audit');

        AuditLogTable::create();

        expect(Schema::hasTable('domain_audit'))->toBeTrue()
            ->and(Schema::hasTable('audit_log'))->toBeFalse();
    });

    it('gives every index a name that fits the identifier limit of each database and no other table shares', function (string $table, array $names): void {
        config()->set('laravel-ddd.audit.table', $table);

        AuditLogTable::create();

        expect(max(array_map(strlen(...), auditIndexNames($table))))->toBeLessThanOrEqual(63)
            ->and(auditIndexNames($table))->toEqualCanonicalizing($names);
    })->with([
        'default' => ['audit_log', ['audit_log_aggregate_index', 'audit_log_change_set_id_index', 'audit_log_occurred_on_index']],
        'longer table name' => ['domain_audit_log', ['domain_audit_log_aggregate_index', 'domain_audit_log_change_set_id_index', 'domain_audit_log_occurred_on_index']],
        'table name as long as PostgreSQL allows' => fn (): array => [str_repeat('a', 63), hashedAuditIndexNames(str_repeat('a', 63))],
        'table name with a hyphen' => fn (): array => ['tenant-a_audit_log', hashedAuditIndexNames('tenant-a_audit_log')],
        // SQLite cannot hold Audit_Log next to audit_log, PostgreSQL can.
        'table name with capitals' => fn (): array => ['Audit_Log', hashedAuditIndexNames('Audit_Log')],
    ]);

    it('creates two audit tables in one database', function (string $first, string $second): void {
        foreach ([$first, $second] as $table) {
            config()->set('laravel-ddd.audit.table', $table);
            AuditLogTable::create();
        }

        expect(auditIndexNames($first))->toHaveCount(3)
            ->and(auditIndexNames($second))->toHaveCount(3)
            ->and(array_intersect(auditIndexNames($first), auditIndexNames($second)))->toBe([]);
    })->with([
        'short names' => ['audit_log', 'domain_audit_log'],
        'hyphen and underscore' => ['tenant-a_audit_log', 'tenant_a_audit_log'],
        'long names with the same beginning' => [str_repeat('a', 60).'_1', str_repeat('a', 60).'_2'],
    ]);

    it('creates an audit table per table prefix in one database', function (): void {
        AuditLogTable::create();
        DB::connection()->setTablePrefix('tenant_');

        AuditLogTable::create();

        expect(auditIndexNames('audit_log'))->toEqualCanonicalizing([
            'tenant_audit_log_aggregate_index', 'tenant_audit_log_change_set_id_index', 'tenant_audit_log_occurred_on_index',
        ]);
    });
});
