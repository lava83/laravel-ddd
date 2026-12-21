<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Collection;
use Lava83\LaravelDdd\Domain\ValueObjects\Business\Money;
use Lava83\LaravelDdd\Domain\ValueObjects\Communication\Email;
use Lava83\LaravelDdd\Domain\ValueObjects\ValueObject;
use Lava83\LaravelDdd\Infrastructure\Audit\AuditSerializer;
use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\ValueNotAuditable;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestAccount;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestCodeId;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestInheritedNote;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestNote;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\AuditTestUnbackedState;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\EntityTestId;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\EntityTestStatus;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestAccountRenamed;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Events\AuditTestSecretRotated;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\ValueObjects\Identity\IntegerTestId;
use Ramsey\Uuid\Uuid;

describe('AuditSerializer::value()', function (): void {
    it('stores a value by the serialization rule', function (mixed $value, mixed $stored): void {
        expect((new AuditSerializer)->value(value($value)))->toBe($stored);
    })->with([
        'null' => [null, null],
        'bool' => [true, true],
        'int' => [7, 7],
        'float' => [1.5, 1.5],
        'string' => ['text', 'text'],
        'uuid identity' => [fn () => EntityTestId::fromString('01890a5d-ac96-774b-bcce-b302099a8057'), '01890a5d-ac96-774b-bcce-b302099a8057'],
        'integer identity' => [fn () => IntegerTestId::fromInt(12), 12],
        'identity by its value, not its json form' => [fn () => AuditTestCodeId::fromString('A-1'), 'A-1'],
        'ramsey uuid' => [fn () => Uuid::fromString('01890a5d-ac96-774b-bcce-b302099a8057'), '01890a5d-ac96-774b-bcce-b302099a8057'],
        'backed enum' => [EntityTestStatus::Archived, 'archived'],
        'date' => [fn () => CarbonImmutable::parse('2026-03-01 10:00:00', 'Europe/Berlin'), '2026-03-01T10:00:00+01:00'],
        'value object by jsonSerialize' => [fn () => Email::fromString('ann@example.com'), 'ann@example.com'],
        'value object with array form' => [fn () => Money::euros(5), ['amount' => 0.05, 'currency' => 'EUR', 'symbol' => '€']],
        'array element by element' => [fn () => ['status' => EntityTestStatus::Active, 'ids' => [IntegerTestId::fromInt(1)]], ['status' => 'active', 'ids' => [1]]],
        'collection element by element' => [fn () => new Collection(['a' => EntityTestStatus::Active]), ['a' => 'active']],
        'arrayable' => [fn () => new class implements Arrayable
        {
            public function toArray(): array
            {
                return ['status' => EntityTestStatus::Active];
            }
        }, ['status' => 'active']],
        'json serializable' => [fn () => new class implements JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                return ['status' => EntityTestStatus::Archived];
            }
        }, ['status' => 'archived']],
    ]);

    it('stores a child entity as its id and its redacted domain state, recursively', function (): void {
        $note = new AuditTestNote(IntegerTestId::fromInt(3), 'call back', '1234');

        expect((new AuditSerializer)->value(new Collection([$note])))->toBe([
            ['id' => 3, 'state' => ['body' => 'call back', 'pin' => '[redacted]']],
        ]);
    });

    it('stores an Arrayable child entity in a collection by the rule, not by its toArray()', function (): void {
        $child = new class(IntegerTestId::fromInt(5), 'call back', '1234') extends AuditTestInheritedNote implements Arrayable
        {
            public function toArray(): array
            {
                return ['body' => $this->body, 'pin' => $this->pin];
            }
        };

        expect((new AuditSerializer)->value(new Collection([$child])))->toBe([
            ['id' => 5, 'state' => ['body' => 'call back', 'pin' => '[redacted]']],
        ]);
    });

    it('stores an Arrayable value object by its jsonSerialize(), not by its toArray()', function (): void {
        $valueObject = new class extends ValueObject implements Arrayable
        {
            public function jsonSerialize(): string
            {
                return 'json form';
            }

            public function toArray(): array
            {
                return ['array' => 'form'];
            }

            public function __toString(): string
            {
                return 'string form';
            }

            protected function validate(): array
            {
                return [];
            }
        };

        expect((new AuditSerializer)->value($valueObject))->toBe('json form');
    });

    it('redacts a sensitive property declared by a parent class', function (): void {
        $child = new class(IntegerTestId::fromInt(4), 'call back', '1234') extends AuditTestInheritedNote {};

        expect((new AuditSerializer)->value($child))->toBe([
            'id' => 4,
            'state' => ['body' => 'call back', 'pin' => '[redacted]'],
        ]);
    });

    it('throws for a value the rule cannot store, instead of writing {}', function (mixed $value, string $type): void {
        $value = value($value);

        expect(fn () => (new AuditSerializer)->value($value))->toThrow(ValueNotAuditable::class, "[{$type}]");
    })->with([
        'plain object' => [fn () => new stdClass, 'stdClass'],
        'pure enum' => [AuditTestUnbackedState::Open, AuditTestUnbackedState::class],
        'nested in an array' => [fn () => ['inner' => new stdClass], 'stdClass'],
        'nested in a collection' => [fn () => new Collection([new stdClass]), 'stdClass'],
        'a closure' => [fn () => fn (): int => 1, 'Closure'],
    ]);

    it('throws for an object that serializes to itself, instead of recursing without end', function (): void {
        $value = new class implements JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                return $this;
            }
        };

        expect(fn () => (new AuditSerializer)->value($value))->toThrow(ValueNotAuditable::class);
    });
});

describe('AuditSerializer state changes', function (): void {
    it('turns a captured dirty state into old and new per property, redacted', function (): void {
        $account = new AuditTestAccount(EntityTestId::generate(), 'Alpha', 'old-secret');

        $changes = (new AuditSerializer)->changes($account, [
            'old_name' => 'Alpha',
            'new_name' => 'Beta',
            'old_secret' => 'old-secret',
            'new_secret' => 'new-secret',
        ]);

        expect($changes)->toBe([
            'name' => ['old' => 'Alpha', 'new' => 'Beta'],
            'secret' => ['old' => '[redacted]', 'new' => '[redacted]'],
        ]);
    });

    it('turns a captured initial state into a change from nothing per property, redacted', function (): void {
        $account = new AuditTestAccount(EntityTestId::generate(), 'Alpha', 's3cret');

        expect((new AuditSerializer)->initialState($account, $account->auditState()['state']))->toBe([
            'name' => ['old' => null, 'new' => 'Alpha'],
            'secret' => ['old' => null, 'new' => '[redacted]'],
            'notes' => ['old' => null, 'new' => []],
        ]);
    });
});

describe('AuditSerializer::payload()', function (): void {
    it('redacts the old_ and new_ keys of a sensitive property of the aggregate and leaves the event as it was', function (): void {
        $account = new AuditTestAccount(EntityTestId::generate(), 'Alpha', 'old-secret');
        $event = new AuditTestAccountRenamed($account->id(), ['old_secret' => 'old-secret', 'new_secret' => 'new-secret', 'old_name' => 'A', 'new_name' => 'B']);

        expect((new AuditSerializer)->payload($event, $account::class))->toBe([
            'old_secret' => '[redacted]',
            'new_secret' => '[redacted]',
            'old_name' => 'A',
            'new_name' => 'B',
        ])
            ->and($event->eventData()->get('new_secret'))->toBe('new-secret');
    });

    it('redacts the keys the event names in sensitiveKeys()', function (): void {
        $account = new AuditTestAccount(EntityTestId::generate(), 'Alpha', 's3cret');
        $event = new AuditTestSecretRotated($account->id(), ['token' => 'tok-1', 'reason' => 'rotation']);

        expect((new AuditSerializer)->payload($event, $account::class))->toBe(['token' => '[redacted]', 'reason' => 'rotation']);
    });
});
