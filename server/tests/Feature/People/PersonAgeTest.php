<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRepository;
use App\Support\People\AgeBand;
use App\Support\People\PeopleSettings;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\Facades\DB;

/**
 * A person's age band changes with the clock and nothing is written when it does (docs/design.md AGE-1,
 * AGE-7).
 */
final class PersonAgeTest extends PeopleTestCase
{
    public function test_the_band_moves_on_the_birthday_and_nothing_is_stored(): void
    {
        $start = $this->fifteenth();
        $this->travelTo($start);
        $person = $this->fixture->person(15);
        $born = $start->startOfDay()->subYears(15);
        $ages = $this->app->make(PersonAges::class);
        $row = (array) DB::table('people')->where('id', $person->id)->first();
        $entries = DB::table('audit_entries')->count();

        $this->assertSame(15, $ages->getAge($person));
        $this->assertEquals(new AgeBand(0, 16), $ages->getBand($person));

        $this->travelTo($born->addYears(16)->addSecond());
        $this->assertSame(16, $ages->getAge($person));
        $this->assertEquals(new AgeBand(16, 18), $ages->getBand($person));

        $this->travelTo($born->addYears(18)->subSecond());
        $this->assertFalse($ages->isKnownAdult($person));
        $this->travelTo($born->addYears(18)->addSecond());
        $this->assertTrue($ages->isKnownAdult($person));

        $this->assertSame($row, (array) DB::table('people')->where('id', $person->id)->first());
        $this->assertSame($entries, DB::table('audit_entries')->count());
    }

    public function test_the_birthday_comes_at_midnight_where_the_organization_is(): void
    {
        $start = $this->fifteenth();
        $this->travelTo($start);
        $person = $this->fixture->person(30);
        $this->app->make(PersonRepository::class)->correctDateOfBirth($person, $start->startOfDay()->subYears(18)->addDay());
        $ages = $this->app->make(PersonAges::class);
        $this->travelTo($start->setTime(20, 0));

        $this->assertSame(17, $ages->getAge($person));
        $this->settings->set(PeopleSettings::TIME_ZONE, 'Pacific/Kiritimati');
        $this->assertSame(18, $ages->getAge($person));
        $this->assertTrue($ages->isKnownAdult($person));
        $this->settings->set(PeopleSettings::TIME_ZONE, 'Etc/UTC');
        $this->assertFalse($ages->isKnownAdult($person));
    }

    public function test_a_person_made_as_an_age_is_that_age_in_the_evening_west_of_utc(): void
    {
        $this->settings->set(PeopleSettings::TIME_ZONE, 'America/Los_Angeles');
        $this->travelTo($this->fifteenth()->addDay()->setTime(3, 0));
        $ages = $this->app->make(PersonAges::class);

        $person = $this->fixture->person(18);

        $this->assertSame(18, $ages->getAge($person));
        $this->assertTrue($ages->isKnownAdult($person));
    }

    public function test_age_bands_the_reader_cannot_read_are_refused_before_they_are_stored(): void
    {
        $checks = $this->app->make(SettingChecks::class);

        $this->assertNull($checks->problem(PeopleSettings::AGE_BANDS, [0, 13, 18]));
        $this->assertIsString($checks->problem(PeopleSettings::AGE_BANDS, [5, 18]));
        $this->assertIsString($checks->problem(PeopleSettings::AGE_BANDS, [0, 18, 16]));
        $this->assertIsString($checks->problem(PeopleSettings::AGE_BANDS, ['under' => 0, 'over' => 18]));
    }
}
