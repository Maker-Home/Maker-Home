<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\People\SuspensionRepository;
use App\Models\People\Person;

/**
 * The people fixture builds each of its shapes through the part's services, with an audit entry for every record it
 * makes (docs/codingStandards.md, Tests).
 */
final class PersonFixtureTest extends PeopleTestCase
{
    public function test_the_samples_are_one_of_each_shape(): void
    {
        $samples = $this->fixture->samples();

        $this->assertCount(6, $samples);
        [$signedIn, $detailed, $payer, $adult, $minor, $suspended] = $samples;
        $this->assertNotNull($this->app->make(SignInAddressRepository::class)->findForPerson($signedIn));
        $this->assertNotNull($detailed->postalAddress());
        $this->assertSame($payer->id, $this->app->make(HouseholdRepository::class)->findForPerson($adult)?->payer_person_id);
        $this->assertTrue($this->app->make(PersonAges::class)->isKnownUnder18($minor));
        $this->assertTrue($this->app->make(SuspensionRepository::class)->isSuspended($suspended));
        foreach ($samples as $person) {
            $this->assertInstanceOf(Person::class, $person);
            $this->assertSame(1, $this->entries('person', $person->public_id, 'created'));
        }
    }

    public function test_a_person_made_at_an_age_is_that_age_today(): void
    {
        $this->travelTo($this->fifteenth()->setTime(23, 59, 59));

        $this->assertSame(12, $this->app->make(PersonAges::class)->getAge($this->fixture->person(12)));
    }
}
