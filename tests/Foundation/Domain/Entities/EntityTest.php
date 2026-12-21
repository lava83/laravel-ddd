<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Lava83\LaravelDdd\Domain\Exceptions\ValidationException;
use Lava83\LaravelDdd\Infrastructure\Mappers\Exceptions\NoMapperFoundForEntity;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\BodyPropertyEntity;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\EntityTestId;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\EntityTestModel;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\EntityTestStatus;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\EntityTestSubject;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\RichEntity;
use Lava83\LaravelDdd\Tests\Fixtures\Domain\Entities\ValidatingEntity;
use Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Mappers\EntityTestMapper;

/**
 * Rebuild an EntityTestSubject from persisted model state.
 *
 * Timestamps and version belong to the base Entity and are only ever set via
 * hydrate() — an extending entity never forwards them to the parent
 * constructor. This reconstitutes through the real fromState()/hydrate() path so
 * tests can arrange created_at / updated_at / version without breaking that rule.
 *
 * @param  array<string, mixed>  $state  Model attribute overrides.
 */
function reconstituteSubject(array $state = []): EntityTestSubject
{
    $model = (new EntityTestModel)->newFromBuilder(array_merge([
        'id' => EntityTestId::generate()->value(),
        'name' => 'Alice',
        'created_at' => CarbonImmutable::now(),
        'updated_at' => null,
        'version' => 1,
    ], $state));

    return EntityTestSubject::fromState($model);
}

describe('construction and validation', function (): void {
    it('constructs with sensible defaults', function (): void {
        $entity = new EntityTestSubject(EntityTestId::generate(), 'Alice');

        expect($entity->version())->toBe(1)
            ->and($entity->isValid())->toBeTrue()
            ->and($entity->validate())->toBe([])
            ->and($entity->isDirty())->toBeFalse();
    });

    it('builds a fresh entity through the create factory', function (): void {
        $entity = EntityTestSubject::create('Alice');

        expect($entity)->toBeInstanceOf(EntityTestSubject::class)
            ->and($entity->id())->toBeInstanceOf(EntityTestId::class)
            ->and($entity->name())->toBe('Alice')
            ->and($entity->version())->toBe(1)
            ->and($entity->isDirty())->toBeFalse();
    });

    it('mints a distinct identity on each create call', function (): void {
        $first = EntityTestSubject::create('Alice');
        $second = EntityTestSubject::create('Alice');

        expect($first->id()->equals($second->id()))->toBeFalse();
    });

    it('throws from the constructor when an overridden invariant is violated', function (): void {
        expect(fn () => new ValidatingEntity(EntityTestId::generate(), '   '))
            ->toThrow(ValidationException::class, 'Name is required');
    });

    it('keys the constructor error by property', function (): void {
        try {
            new ValidatingEntity(EntityTestId::generate(), '   ');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toBe(['name' => ['Name is required']]);

            return;
        }

        $this->fail('Expected a ValidationException');
    });

    it('constructs when the overridden invariant holds', function (): void {
        $entity = new ValidatingEntity(EntityTestId::generate(), 'Bob');

        expect($entity->isValid())->toBeTrue()
            ->and($entity->validate())->toBe([]);
    });
});

describe('invariants on update', function (): void {
    it('rejects an update that violates an invariant, keyed by property', function (): void {
        $entity = new ValidatingEntity(EntityTestId::generate(), 'Bob');

        try {
            $entity->rename('   ');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toBe(['name' => ['Name is required']])
                ->and($exception->getMessage())->toBe('Name is required');

            return;
        }

        $this->fail('Expected a ValidationException');
    });

    it('leaves the entity untouched when the update is rejected', function (): void {
        $entity = new ValidatingEntity(EntityTestId::generate(), 'Bob');
        $updatedAt = $entity->updatedAt();

        try {
            $entity->rename('   ');
        } catch (ValidationException) {
            // asserted below
        }

        expect($entity->name())->toBe('Bob')
            ->and($entity->version())->toBe(1)
            ->and($entity->updatedAt()->getTimestamp())->toBe($updatedAt->getTimestamp())
            ->and($entity->isDirty())->toBeFalse()
            ->and($entity->isValid())->toBeTrue();
    });

    it('rolls back every property of a rejected multi-property update', function (): void {
        $entity = new ValidatingEntity(EntityTestId::generate(), 'Bob', 'first');

        expect(fn () => $entity->relabel('   ', 'second'))->toThrow(ValidationException::class);

        expect($entity->name())->toBe('Bob')
            ->and($entity->label())->toBe('first')
            ->and($entity->version())->toBe(1);
    });

    it('still applies a valid update', function (): void {
        $entity = new ValidatingEntity(EntityTestId::generate(), 'Bob');

        $entity->rename('Alice');

        expect($entity->name())->toBe('Alice')
            ->and($entity->version())->toBe(2)
            ->and($entity->dirty()->toArray())->toBe(['old_name' => 'Bob', 'new_name' => 'Alice']);
    });

    it('accepts a repeated update after a rejected one', function (): void {
        $entity = new ValidatingEntity(EntityTestId::generate(), 'Bob');

        expect(fn () => $entity->rename(''))->toThrow(ValidationException::class);

        $entity->rename('Alice');

        expect($entity->name())->toBe('Alice')
            ->and($entity->version())->toBe(2);
    });

    it('runs idFromPersistence through the validation gate without side effects', function (): void {
        $entity = new ValidatingEntity(EntityTestId::generate(), 'Bob');
        $id = $entity->id();

        $entity->idFromPersistence(EntityTestId::fromString($id->value()));

        expect($entity->version())->toBe(1)
            ->and($entity->isValid())->toBeTrue();
    });
});

describe('identity and equality', function (): void {
    it('exposes its identity', function (): void {
        $id = EntityTestId::generate();

        expect((new EntityTestSubject($id, 'Alice'))->id())->toBe($id);
    });

    it('is equal to another instance of the same type with the same id', function (): void {
        $id = EntityTestId::generate();

        $a = new EntityTestSubject($id, 'Alice');
        $b = new EntityTestSubject(EntityTestId::fromString($id->value()), 'Different name');

        expect($a->equals($b))->toBeTrue();
    });

    it('is not equal when the id differs', function (): void {
        $a = new EntityTestSubject(EntityTestId::generate(), 'Alice');
        $b = new EntityTestSubject(EntityTestId::generate(), 'Alice');

        expect($a->equals($b))->toBeFalse();
    });

    it('is not equal across entity types even with the same id', function (): void {
        $id = EntityTestId::generate();

        $subject = new EntityTestSubject($id, 'Alice');
        $other = new BodyPropertyEntity(EntityTestId::fromString($id->value()));

        expect($subject->equals($other))->toBeFalse();
    });

    it('renders a debug string', function (): void {
        $id = EntityTestId::generate();
        $entity = new EntityTestSubject($id, 'Alice');

        expect((string) $entity)
            ->toBe(EntityTestSubject::class.'[id='.$id->value().', version=1]');
    });
});

describe('timestamps and version accessors', function (): void {
    it('returns the created and updated timestamps', function (): void {
        $createdAt = CarbonImmutable::now()->subDays(3);
        $updatedAt = CarbonImmutable::now()->subDay();

        $entity = reconstituteSubject(['created_at' => $createdAt, 'updated_at' => $updatedAt]);

        expect($entity->createdAt()->getTimestamp())->toBe($createdAt->getTimestamp())
            ->and($entity->updatedAt()->getTimestamp())->toBe($updatedAt->getTimestamp());
    });

    describe('when the entity was never updated', function (): void {
        it('falls back to createdAt', function (): void {
            $createdAt = CarbonImmutable::now()->subDays(3);

            $entity = reconstituteSubject(['created_at' => $createdAt, 'updated_at' => null]);

            expect($entity->updatedAt()->getTimestamp())->toBe($createdAt->getTimestamp());
        });

        it('returns the same value on every call, however much time passes', function (): void {
            $entity = new EntityTestSubject(EntityTestId::generate(), 'Alice');

            $first = $entity->updatedAt();

            $this->travel(5)->minutes();

            expect($entity->updatedAt()->getTimestamp())->toBe($first->getTimestamp())
                ->and($entity->updatedAt()->getTimestamp())->toBe($entity->createdAt()->getTimestamp());
        });

        it('keeps reporting a null updated_at for persistence', function (): void {
            $entity = new EntityTestSubject(EntityTestId::generate(), 'Alice');

            expect($entity->toArray()['updated_at'])->toBeNull();
        });

        it('mirrors createdAt in the auditing metadata', function (): void {
            $entity = new EntityTestSubject(EntityTestId::generate(), 'Alice');

            $this->travel(5)->minutes();

            expect($entity->metadata()['updated_at'])->toBe($entity->metadata()['created_at']);
        });
    });

    it('computes age helpers against frozen time', function (): void {
        $entity = reconstituteSubject(['created_at' => CarbonImmutable::now()->subSeconds(90)]);

        expect($entity->ageInSeconds())->toBe(90)
            ->and($entity->isOlderThan('1 minute'))->toBeTrue()
            ->and($entity->isOlderThan('1 hour'))->toBeFalse();
    });

    it('reports recent creation and update windows', function (): void {
        $fresh = reconstituteSubject(['updated_at' => CarbonImmutable::now()]);
        $stale = reconstituteSubject([
            'created_at' => CarbonImmutable::now()->subHour(),
            'updated_at' => null,
        ]);

        expect($fresh->isRecentlyCreated())->toBeTrue()
            ->and($fresh->isRecentlyUpdated())->toBeTrue()
            ->and($stale->isRecentlyCreated())->toBeFalse()
            ->and($stale->isRecentlyUpdated())->toBeFalse();
    });
});

describe('change tracking via updateEntity', function (): void {
    it('takes the changes as an array or as a collection', function (Closure $changes): void {
        $entity = new EntityTestSubject(EntityTestId::generate(), 'Old');

        $diff = $entity->update($changes());

        expect($entity->name())->toBe('New')
            ->and($entity->version())->toBe(2)
            ->and($diff->all())->toBe(['old_name' => 'Old', 'new_name' => 'New']);
    })->with([
        'array' => [fn () => ['name' => 'New']],
        'collection' => [fn () => new Collection(['name' => 'New'])],
    ]);

    it('applies a change, bumps the version and touches updatedAt', function (): void {
        $createdAt = CarbonImmutable::now()->subDays(2);
        $entity = reconstituteSubject([
            'name' => 'Old',
            'created_at' => $createdAt,
            'updated_at' => CarbonImmutable::now()->subDay(),
        ]);

        $entity->rename('New');

        expect($entity->name())->toBe('New')
            ->and($entity->version())->toBe(2)
            ->and($entity->createdAt()->getTimestamp())->toBe($createdAt->getTimestamp())
            ->and($entity->updatedAt()->getTimestamp())->toBe(CarbonImmutable::now()->getTimestamp());
    });

    it('records the diff under old_/new_ prefixed keys', function (): void {
        $entity = new EntityTestSubject(EntityTestId::generate(), 'Old');

        $entity->rename('New');

        expect($entity->isDirty())->toBeTrue()
            ->and($entity->dirty())->toBeInstanceOf(Collection::class)
            ->and($entity->dirty()->toArray())->toBe([
                'old_name' => 'Old',
                'new_name' => 'New',
            ]);
    });

    it('produces an empty dirty collection and no version bump for unchanged input', function (): void {
        $entity = new EntityTestSubject(EntityTestId::generate(), 'Same');

        $dirty = $entity->rename('Same');

        expect($dirty->toArray())->toBe([])
            ->and($entity->isDirty())->toBeFalse()
            ->and($entity->version())->toBe(1);
    });

    it('diffs but does not apply a non-promoted (body-declared) property', function (): void {
        $entity = new BodyPropertyEntity(EntityTestId::generate());

        $entity->changeStatus('archived');

        expect($entity->status())->toBe('active')
            ->and($entity->version())->toBe(2)
            ->and($entity->dirty()->toArray())->toBe([
                'old_status' => 'active',
                'new_status' => 'archived',
            ]);
    });

    it('treats idFromPersistence with an equal id as a no-op', function (): void {
        $id = EntityTestId::generate();
        $entity = new EntityTestSubject($id, 'Alice');

        $entity->idFromPersistence(EntityTestId::fromString($id->value()));

        expect($entity->version())->toBe(1)
            ->and($entity->isDirty())->toBeFalse();
    });
});

describe('dirty state across several calls', function (): void {
    it('keeps an earlier change when a later call changes nothing', function (): void {
        $entity = new ValidatingEntity(EntityTestId::generate(), 'Bob');

        $entity->rename('Alice');
        $diff = $entity->relabel('Alice', 'default');

        expect($diff->all())->toBe([])
            ->and($entity->isDirty())->toBeTrue()
            ->and($entity->dirty()->all())->toBe(['old_name' => 'Bob', 'new_name' => 'Alice'])
            ->and($entity->version())->toBe(2);
    });

    it('adds up the changes of different properties', function (): void {
        $entity = new ValidatingEntity(EntityTestId::generate(), 'Bob');

        $entity->rename('Alice');
        $entity->relabel('Alice', 'second');

        expect($entity->dirty()->all())->toBe([
            'old_name' => 'Bob',
            'new_name' => 'Alice',
            'old_label' => 'default',
            'new_label' => 'second',
        ]);
    });

    it('keeps the first old_ and the last new_ value of a property, but returns the diff of the call', function (): void {
        $entity = new EntityTestSubject(EntityTestId::generate(), 'First');

        $entity->rename('Second');
        $diff = $entity->rename('Third');

        expect($diff->all())->toBe(['old_name' => 'Second', 'new_name' => 'Third'])
            ->and($entity->dirty()->all())->toBe(['old_name' => 'First', 'new_name' => 'Third'])
            ->and($entity->version())->toBe(3);
    });

    it('treats A -> B -> A as no change and restores version and updatedAt', function (): void {
        $updatedAt = CarbonImmutable::now()->subDay();
        $entity = reconstituteSubject(['name' => 'A', 'updated_at' => $updatedAt, 'version' => 4]);

        $entity->rename('B');
        $entity->rename('A');

        expect($entity->isDirty())->toBeFalse()
            ->and($entity->version())->toBe(4)
            ->and($entity->updatedAt()->getTimestamp())->toBe($updatedAt->getTimestamp());
    });

    it('restores a null updatedAt on a fresh entity after A -> B -> A', function (): void {
        $entity = new EntityTestSubject(EntityTestId::generate(), 'A');

        $entity->rename('B');
        $entity->rename('A');

        expect($entity->isDirty())->toBeFalse()
            ->and($entity->version())->toBe(1)
            ->and($entity->toArray()['updated_at'])->toBeNull();
    });

    it('drops only the property that is back at its original value', function (): void {
        $entity = new ValidatingEntity(EntityTestId::generate(), 'Bob');

        $entity->relabel('Alice', 'second');
        $entity->rename('Bob');

        expect($entity->dirty()->all())->toBe(['old_label' => 'default', 'new_label' => 'second'])
            ->and($entity->version())->toBe(3);
    });

    it('keeps the changes of earlier calls when a later one is rejected', function (): void {
        $entity = new ValidatingEntity(EntityTestId::generate(), 'Bob');
        $entity->rename('Alice');

        expect(fn () => $entity->rename('   '))->toThrow(ValidationException::class);

        expect($entity->name())->toBe('Alice')
            ->and($entity->dirty()->all())->toBe(['old_name' => 'Bob', 'new_name' => 'Alice'])
            ->and($entity->version())->toBe(2);
    });

    it('starts clean after hydrate, with the hydrated state as the new baseline', function (): void {
        $id = EntityTestId::generate();
        $entity = new EntityTestSubject($id, 'Old');
        $entity->rename('Saved');

        $updatedAt = CarbonImmutable::now()->subHour();
        $entity->hydrate((new EntityTestModel)->newFromBuilder([
            'id' => $id->value(),
            'name' => 'Saved',
            'updated_at' => $updatedAt,
            'version' => 2,
        ]));

        expect($entity->isDirty())->toBeFalse();

        $entity->rename('Other');
        $entity->rename('Saved');

        expect($entity->isDirty())->toBeFalse()
            ->and($entity->version())->toBe(2)
            ->and($entity->updatedAt()->getTimestamp())->toBe($updatedAt->getTimestamp());
    });

    it('leaves no id change behind when hydrate brings a new key', function (): void {
        $entity = new EntityTestSubject(EntityTestId::generate(), 'Fresh');

        $entity->hydrate((new EntityTestModel)->newFromBuilder([
            'id' => EntityTestId::generate()->value(),
            'name' => 'Fresh',
            'version' => 1,
        ]));

        expect($entity->isDirty())->toBeFalse();
    });
});

describe('hasChanged type semantics', function (): void {
    it('ignores a CarbonImmutable with the same instant and timezone', function (): void {
        $entity = new RichEntity(EntityTestId::generate(), moment: CarbonImmutable::now());

        expect($entity->changeMoment(CarbonImmutable::now())->toArray())->toBe([])
            ->and($entity->version())->toBe(1);
    });

    it('detects a CarbonImmutable timezone change at the same instant', function (): void {
        $entity = new RichEntity(EntityTestId::generate(), moment: CarbonImmutable::now());

        expect($entity->changeMoment(CarbonImmutable::now()->setTimezone('Europe/Berlin'))->isNotEmpty())
            ->toBeTrue()
            ->and($entity->version())->toBe(2);
    });

    it('compares backed enums by value', function (): void {
        $entity = new RichEntity(EntityTestId::generate(), status: EntityTestStatus::Active);

        expect($entity->changeStatus(EntityTestStatus::Active)->toArray())->toBe([])
            ->and($entity->changeStatus(EntityTestStatus::Archived)->isNotEmpty())->toBeTrue()
            ->and($entity->status())->toBe(EntityTestStatus::Archived);
    });

    it('compares stringable value objects by their string form', function (): void {
        $label = EntityTestId::generate();
        $entity = new RichEntity(EntityTestId::generate(), label: $label);

        expect($entity->changeLabel(EntityTestId::fromString($label->value()))->toArray())->toBe([])
            ->and($entity->changeLabel(EntityTestId::generate())->isNotEmpty())->toBeTrue();
    });

    it('compares nested entities by identity, not by their other state', function (): void {
        $relatedId = EntityTestId::generate();
        $entity = new RichEntity(
            EntityTestId::generate(),
            related: new EntityTestSubject($relatedId, 'Original'),
        );

        $sameIdentity = new EntityTestSubject(EntityTestId::fromString($relatedId->value()), 'Renamed');
        $otherIdentity = new EntityTestSubject(EntityTestId::generate(), 'Original');

        expect($entity->changeRelated($sameIdentity)->toArray())->toBe([])
            ->and($entity->changeRelated($otherIdentity)->isNotEmpty())->toBeTrue();
    });
});

describe('hasChanged collection semantics', function (): void {
    it('ignores a distinct collection instance holding equal values', function (): void {
        $entity = new RichEntity(EntityTestId::generate(), members: collect(['one', 'two']));

        expect($entity->changeMembers(collect(['one', 'two']))->toArray())->toBe([])
            ->and($entity->version())->toBe(1);
    });

    it('detects a changed element', function (): void {
        $entity = new RichEntity(EntityTestId::generate(), members: collect(['one', 'two']));

        expect($entity->changeMembers(collect(['one', 'three']))->isNotEmpty())->toBeTrue()
            ->and($entity->members()->all())->toBe(['one', 'three']);
    });

    it('detects an added and a removed element', function (): void {
        $entity = new RichEntity(EntityTestId::generate(), members: collect(['one']));

        expect($entity->changeMembers(collect(['one', 'two']))->isNotEmpty())->toBeTrue()
            ->and($entity->changeMembers(collect(['one']))->isNotEmpty())->toBeTrue()
            ->and($entity->members()->all())->toBe(['one']);
    });

    it('treats reordered elements as a change, because keys are part of the comparison', function (): void {
        $entity = new RichEntity(EntityTestId::generate(), members: collect(['one', 'two']));

        expect($entity->changeMembers(collect(['two', 'one']))->isNotEmpty())->toBeTrue();
    });

    it('detects a gap in the keys left behind by reject()', function (): void {
        $entity = new RichEntity(EntityTestId::generate(), members: collect(['one', 'two']));

        $withoutFirst = $entity->members()->reject(fn (string $member): bool => $member === 'one');

        expect($withoutFirst->keys()->all())->toBe([1])
            ->and($entity->changeMembers($withoutFirst)->isNotEmpty())->toBeTrue();
    });

    it('compares elements by the same type rules as any other property', function (): void {
        $moment = CarbonImmutable::now();
        $entity = new RichEntity(EntityTestId::generate(), members: collect([
            EntityTestStatus::Active,
            $moment,
            collect(['nested']),
        ]));

        $equal = collect([EntityTestStatus::Active, $moment->setTimezone($moment->getTimezone()), collect(['nested'])]);
        $nestedDiffers = collect([EntityTestStatus::Active, $moment, collect(['other'])]);

        expect($entity->changeMembers($equal)->toArray())->toBe([])
            ->and($entity->changeMembers($nestedDiffers)->isNotEmpty())->toBeTrue();
    });

    it('compares entity elements by their state, not by their identity', function (): void {
        $entity = new RichEntity(EntityTestId::generate(), members: collect([
            new EntityTestSubject(EntityTestId::generate(), 'Child'),
        ]));

        // A child rebuilt from input carries a fresh identity but the same
        // state - nothing worth recording as a change.
        $sameState = collect([new EntityTestSubject(EntityTestId::generate(), 'Child')]);
        $otherState = collect([new EntityTestSubject(EntityTestId::generate(), 'Renamed')]);

        expect($entity->changeMembers($sameState)->toArray())->toBe([])
            ->and($entity->changeMembers($otherState)->isNotEmpty())->toBeTrue();
    });

    it('detects a state change on an element that kept its identity', function (): void {
        $childId = EntityTestId::generate();
        $entity = new RichEntity(EntityTestId::generate(), members: collect([
            new EntityTestSubject($childId, 'Child'),
        ]));

        $renamed = collect([new EntityTestSubject(EntityTestId::fromString($childId->value()), 'Renamed')]);

        expect($entity->changeMembers($renamed)->isNotEmpty())->toBeTrue();
    });

    it('treats an element of another entity class as a change', function (): void {
        $entity = new RichEntity(EntityTestId::generate(), members: collect([
            new EntityTestSubject(EntityTestId::generate(), 'Child'),
        ]));

        expect($entity->changeMembers(collect([new BodyPropertyEntity(EntityTestId::generate())]))->isNotEmpty())
            ->toBeTrue();
    });

    it('cannot see an in-place mutation re-submitted as the same instance', function (): void {
        $entity = new RichEntity(EntityTestId::generate(), members: collect(['one']));

        $entity->members()->push('two');

        // Current and new are one and the same object, so there is no earlier
        // state left to compare against. Hand over a new collection instead.
        expect($entity->changeMembers($entity->members())->toArray())->toBe([])
            ->and($entity->members())->toHaveCount(2);
    });
});

describe('serialization and hydration', function (): void {
    it('serializes the base state to an array', function (): void {
        $id = EntityTestId::generate();
        $createdAt = CarbonImmutable::now()->subDay();

        $entity = reconstituteSubject([
            'id' => $id->value(),
            'created_at' => $createdAt,
            'updated_at' => null,
            'version' => 4,
        ]);

        expect($entity->toArray())->toBe([
            'id' => $id->value(),
            'created_at' => $createdAt->format('Y-m-d H:i:s'),
            'updated_at' => null,
            'version' => 4,
        ]);
    });

    it('exposes auditing metadata', function (): void {
        $id = EntityTestId::generate();
        $entity = new EntityTestSubject($id, 'Alice');

        expect($entity->metadata())
            ->toHaveKeys(['entity_type', 'entity_id', 'version', 'created_at', 'updated_at', 'age_seconds'])
            ->and($entity->metadata()['entity_type'])->toBe(EntityTestSubject::class)
            ->and($entity->metadata()['entity_id'])->toBe($id->value())
            ->and($entity->metadata()['version'])->toBe(1)
            ->and($entity->metadata()['age_seconds'])->toBe(0);
    });

    it('hydrates timestamps and version off a persisted model', function (): void {
        $createdAt = CarbonImmutable::now()->subDays(2);
        $updatedAt = CarbonImmutable::now()->subDay();

        $model = (new EntityTestModel)->newFromBuilder([
            'id' => EntityTestId::generate()->value(),
            'name' => 'Persisted',
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
            'version' => 7,
        ]);

        $entity = new EntityTestSubject(EntityTestId::generate(), 'Fresh');
        $entity->hydrate($model);

        expect($entity->version())->toBe(7)
            ->and($entity->createdAt()->getTimestamp())->toBe($createdAt->getTimestamp())
            ->and($entity->updatedAt()->getTimestamp())->toBe($updatedAt->getTimestamp());
    });

    it('keeps version and created_at the model does not carry, and stays clean', function (): void {
        $id = EntityTestId::generate();
        $model = (new EntityTestModel)->newFromBuilder([
            'id' => $id->value(),
            'name' => 'Partial',
        ]);

        $entity = new EntityTestSubject($id, 'Fresh');
        $createdAt = $entity->createdAt();
        $entity->hydrate($model);

        expect($entity->createdAt())->toBe($createdAt)
            ->and($entity->version())->toBe(1)
            ->and($entity->persistedVersion())->toBe(1)
            ->and($entity->isDirty())->toBeFalse();
    });

    it('takes persistedVersion from the model, the base of the optimistic lock', function (): void {
        $id = EntityTestId::generate();
        $model = (new EntityTestModel)->newFromBuilder([
            'id' => $id->value(),
            'name' => 'Persisted',
            'version' => 5,
        ]);

        $entity = new EntityTestSubject($id, 'Fresh');
        $entity->hydrate($model);

        expect($entity->version())->toBe(5)
            ->and($entity->persistedVersion())->toBe(5);
    });

    it('is new until it is hydrated from a stored row', function (): void {
        $entity = new EntityTestSubject(EntityTestId::generate(), 'Fresh');

        expect($entity->isPersisted())->toBeFalse()
            ->and(reconstituteSubject()->isPersisted())->toBeTrue();
    });

    it('stays new when hydrated from a model built in memory', function (): void {
        $id = EntityTestId::generate();
        $model = (new EntityTestModel)->forceFill(['id' => $id->value(), 'name' => 'Unsaved']);

        $entity = new EntityTestSubject($id, 'Fresh');
        $entity->hydrate($model);

        expect($model->exists)->toBeFalse()
            ->and($entity->isPersisted())->toBeFalse();
    });

    it('reconstitutes an entity from model state', function (): void {
        $id = EntityTestId::generate();
        $createdAt = CarbonImmutable::now()->subDays(5);

        $model = (new EntityTestModel)->newFromBuilder([
            'id' => $id->value(),
            'name' => 'Persisted',
            'created_at' => $createdAt,
            'updated_at' => null,
            'version' => 3,
        ]);

        $entity = EntityTestSubject::fromState($model);

        expect($entity)->toBeInstanceOf(EntityTestSubject::class)
            ->and($entity->id()->equals($id))->toBeTrue()
            ->and($entity->name())->toBe('Persisted')
            ->and($entity->version())->toBe(3)
            ->and($entity->createdAt()->getTimestamp())->toBe($createdAt->getTimestamp());
    });
});

describe('toState and entityMapper', function (): void {
    it('resolves the exact mapper registered for its concrete class', function (): void {
        $mapper = new EntityTestMapper;
        entity_mapper_resolver()->registerMapper(EntityTestSubject::class, $mapper);

        $entity = new EntityTestSubject(EntityTestId::generate(), 'Alice');

        expect($entity->entityMapper())->toBe($mapper);
    });

    it('keys mapper resolution by the concrete entity class', function (): void {
        $subjectMapper = new EntityTestMapper;
        $bodyMapper = new EntityTestMapper;

        entity_mapper_resolver()
            ->registerMapper(EntityTestSubject::class, $subjectMapper)
            ->registerMapper(BodyPropertyEntity::class, $bodyMapper);

        $subject = new EntityTestSubject(EntityTestId::generate(), 'Alice');
        $body = new BodyPropertyEntity(EntityTestId::generate());

        expect($subject->entityMapper())->toBe($subjectMapper)
            ->and($body->entityMapper())->toBe($bodyMapper);
    });

    it('maps itself to a persistence model through the registered mapper', function (): void {
        entity_mapper_resolver()->registerMapper(EntityTestSubject::class, new EntityTestMapper);

        $entity = new EntityTestSubject(EntityTestId::generate(), 'Alice');

        $model = $entity->toState();

        expect($model)->toBeInstanceOf(EntityTestModel::class)
            ->and($model->getAttribute('id'))->toBe($entity->id()->value())
            ->and($model->getAttribute('name'))->toBe('Alice')
            ->and($model->getAttribute('version'))->toBe(1);
    });

    it('reflects live entity state in the produced model', function (): void {
        entity_mapper_resolver()->registerMapper(EntityTestSubject::class, new EntityTestMapper);

        $entity = new EntityTestSubject(EntityTestId::generate(), 'Old');
        $entity->rename('New');

        $model = $entity->toState();

        expect($model->getAttribute('name'))->toBe('New')
            ->and($model->getAttribute('version'))->toBe(2);
    });

    it('propagates NoMapperFoundForEntity from toState when none is registered', function (): void {
        $entity = new EntityTestSubject(EntityTestId::generate(), 'Alice');

        expect(fn () => $entity->toState())
            ->toThrow(NoMapperFoundForEntity::class, EntityTestSubject::class);
    });

    it('throws from entityMapper when none is registered', function (): void {
        $entity = new EntityTestSubject(EntityTestId::generate(), 'Alice');

        expect(fn () => $entity->entityMapper())
            ->toThrow(NoMapperFoundForEntity::class);
    });
});

describe('auditState()', function (): void {
    it('gives the identity and the domain state of the promoted properties, without the bookkeeping of the base class', function (): void {
        $id = EntityTestId::generate();
        $entity = new EntityTestSubject($id, 'Alpha');
        $entity->rename('Beta');

        $auditState = $entity->auditState();

        expect($auditState['id'])->toBe($id)
            ->and($auditState['state'])->toBe(['name' => 'Beta']);
    });

    it('leaves out a property declared in the class body', function (): void {
        $entity = new BodyPropertyEntity(EntityTestId::generate());

        expect($entity->auditState()['state'])->toBe([]);
    });
});
