<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonMerger;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Api\PathRecords;
use App\Support\PublicId;

/**
 * The people part resolves `personId`, `guardianPersonId` and `householdId` in a path, answering
 * nothing for an unknown id, an id of the wrong shape or a person merged away (docs/design.md SEC-10).
 */
final class PeoplePathsTest extends PeopleTestCase
{
    public function test_a_person_id_resolves_to_the_person_who_stands(): void
    {
        $person = $this->fixture->person();
        $paths = $this->app->make(PathRecords::class);

        foreach (['personId', 'guardianPersonId'] as $parameter) {
            $found = $paths->resolverFor($parameter)->resolve($person->public_id, []);
            $this->assertInstanceOf(Person::class, $found);
            $this->assertSame($person->id, $found->id);
            $this->assertNull($paths->resolverFor($parameter)->resolve('not-an-id', []));
            $this->assertNull($paths->resolverFor($parameter)->resolve(str_repeat('z', PublicId::LENGTH), []));
        }
    }

    public function test_a_merged_person_is_not_found_by_their_id(): void
    {
        $kept = $this->fixture->person();
        $merged = $this->fixture->person();
        $this->app->make(PersonMerger::class)->merge($kept, $merged);

        $this->assertNull($this->app->make(PathRecords::class)->resolverFor('personId')->resolve($merged->public_id, []));
    }

    public function test_a_household_id_resolves_to_the_household(): void
    {
        ['household' => $household] = $this->fixture->household();
        $resolver = $this->app->make(PathRecords::class)->resolverFor('householdId');

        $found = $resolver->resolve($household->public_id, []);
        $this->assertInstanceOf(Household::class, $found);
        $this->assertSame($household->id, $found->id);
        $this->assertNull($resolver->resolve(str_repeat('z', PublicId::LENGTH), []));
    }
}
