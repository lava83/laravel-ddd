<?php

declare(strict_types=1);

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
});
