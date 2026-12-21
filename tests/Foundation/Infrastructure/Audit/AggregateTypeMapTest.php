<?php

declare(strict_types=1);

use Lava83\LaravelDdd\Infrastructure\Audit\AggregateTypeMap;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\AggregateTypeNotMapped;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AggregateTestSubject;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestAccount;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\CounterTestSubject;

describe('AggregateTypeMap', function (): void {
    it('gives the alias mapped for an aggregate class', function (): void {
        AggregateTypeMap::map(['account' => AuditTestAccount::class, 'counter' => CounterTestSubject::class]);

        expect(AggregateTypeMap::aliasFor(AuditTestAccount::class))->toBe('account')
            ->and(AggregateTypeMap::aliasFor(CounterTestSubject::class))->toBe('counter');
    });

    it('throws for a class without an alias', function (): void {
        AggregateTypeMap::map(['account' => AuditTestAccount::class]);

        expect(fn () => AggregateTypeMap::aliasFor(CounterTestSubject::class))
            ->toThrow(AggregateTypeNotMapped::class, 'No audit alias is mapped for aggregate ['.CounterTestSubject::class.']');
    });

    it('merges a further map into the one registered before', function (): void {
        AggregateTypeMap::map(['account' => AuditTestAccount::class]);
        AggregateTypeMap::map(['counter' => CounterTestSubject::class]);

        expect(AggregateTypeMap::aliases())->toBe(['account' => AuditTestAccount::class, 'counter' => CounterTestSubject::class]);
    });

    it('replaces the registered map when told not to merge', function (): void {
        AggregateTypeMap::map(['account' => AuditTestAccount::class]);
        AggregateTypeMap::map(['subject' => AggregateTestSubject::class], merge: false);

        expect(AggregateTypeMap::aliases())->toBe(['subject' => AggregateTestSubject::class]);
    });

    it('starts empty with every application instance', function (): void {
        AggregateTypeMap::map(['account' => AuditTestAccount::class]);

        $this->refreshApplication();

        expect(AggregateTypeMap::aliases())->toBe([]);
    });
});
