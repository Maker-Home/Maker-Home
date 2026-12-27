<?php

declare(strict_types=1);

namespace Tests\Unit\People;

use App\Models\People\Person;
use App\Services\People\PersonAgeService;
use App\Support\CarbonClock;
use App\Support\People\AgeBand;
use App\Support\People\PeopleSettings;
use App\Support\Sessions\AgeLineSettings;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\StaticSettings;

/**
 * A person's age and age band, counted on the organization's days.
 */
final class PersonAgeServiceTest extends TestCase
{
    private StaticSettings $settings;

    private PersonAgeService $ages;

    /** The fifteenth of this month, at midnight UTC: a day every month and year has. */
    private CarbonImmutable $fifteenth;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $clock = new CarbonClock;
        $this->fifteenth = $clock->now()->startOfMonth()->addDays(14);
        $this->settings = new StaticSettings([PeopleSettings::AGE_BANDS => [0, 16, 18], PeopleSettings::TIME_ZONE => 'Etc/UTC']);
        $this->ages = new PersonAgeService($clock, $this->settings);
    }

    #[\Override]
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_a_person_is_a_year_older_on_their_birthday_and_not_the_day_before(): void
    {
        $born = $this->fifteenth->subYears(30);
        $person = $this->born($born);

        $this->assertSame(17, $this->ages->getAgeOnDate($person, $born->addYears(18)->subSecond()));
        $this->assertSame(18, $this->ages->getAgeOnDate($person, $born->addYears(18)));
    }

    public function test_a_person_with_no_date_of_birth_has_no_age_and_no_band(): void
    {
        $person = new Person(['name' => 'Unknown Age']);

        $this->assertNull($this->ages->getAge($person));
        $this->assertNull($this->ages->getBand($person));
        $this->assertFalse($this->ages->isKnownAdult($person));
        $this->assertFalse($this->ages->isKnownUnder18($person));
    }

    public function test_the_band_follows_the_clock(): void
    {
        $born = $this->fifteenth->subYears(20);
        $person = $this->born($born);

        $this->now($born->addYears(16)->subSecond());
        $this->assertEquals(new AgeBand(0, 16), $this->ages->getBand($person));
        $this->assertTrue($this->ages->isKnownUnder18($person));

        $this->now($born->addYears(16)->addSecond());
        $this->assertEquals(new AgeBand(16, 18), $this->ages->getBand($person));

        $this->now($born->addYears(18)->addSecond());
        $this->assertEquals(new AgeBand(18, null), $this->ages->getBand($person));
        $this->assertTrue($this->ages->isKnownAdult($person));
        $this->assertFalse($this->ages->isKnownUnder18($person));
    }

    public function test_the_bands_are_a_setting_whose_lines_can_move(): void
    {
        $this->settings->set('ageBands', [0, 13, 16, 21]);
        $person = $this->born($this->fifteenth->subYears(16));
        $this->now($this->fifteenth->setTime(12, 0));

        $this->assertEquals([new AgeBand(0, 13), new AgeBand(13, 16), new AgeBand(16, 21), new AgeBand(21, null)], $this->ages->listBands());
        $this->assertEquals(new AgeBand(16, 21), $this->ages->getBand($person));
        $this->assertFalse($this->ages->isKnownAdult($person));
    }

    public function test_bands_that_do_not_start_at_zero_or_do_not_rise_are_refused(): void
    {
        foreach ([[], [5, 18], [0, 18, 16], [0, '16'], [1 => 0, 2 => 16]] as $bands) {
            $this->settings->set('ageBands', $bands);
            try {
                $this->ages->listBands();
                $this->fail('The bands '.json_encode($bands).' were taken.');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_day_counts_in_the_organizations_time_zone(): void
    {
        $born = $this->fifteenth->subYears(30);
        $person = $this->born($born);
        $evening = $born->addYears(18)->subDay()->setTime(20, 0);

        $this->assertSame(17, $this->ages->getAgeOnDate($person, $evening));
        $this->settings->set('organizationTimeZone', 'Pacific/Kiritimati');
        $this->assertSame(18, $this->ages->getAgeOnDate($person, $evening));
    }

    public function test_the_day_is_not_counted_without_the_organizations_time_zone(): void
    {
        $ages = new PersonAgeService(new CarbonClock, new StaticSettings([PeopleSettings::AGE_BANDS => [0, 16, 18]]));

        $this->expectException(\LogicException::class);
        $ages->getAge($this->born($this->fifteenth->subYears(30)));
    }

    public function test_today_is_midnight_where_the_organization_is(): void
    {
        $this->now($this->fifteenth->setTime(20, 0));
        $this->settings->set('organizationTimeZone', 'Pacific/Kiritimati');

        $today = $this->ages->today();

        $this->assertSame($this->fifteenth->addDay()->format('Y-m-d').' 00:00:00', $today->format('Y-m-d H:i:s'));
        $this->assertSame('Pacific/Kiritimati', $today->getTimezone()->getName());
    }

    public function test_the_check_of_the_bands_refuses_what_the_reader_cannot_read(): void
    {
        $check = PeopleSettings::checks()[PeopleSettings::AGE_BANDS];

        $this->assertNull($check([0, 16, 18]));
        $this->assertNull($check([0, 13, 16, 21]));
        foreach ([[], [5, 18], [0, 18, 16], [0, 16, 16], [0, '16'], ['a' => 0, 'b' => 16], [0, 16.5], 'list', 0, true] as $value) {
            $this->assertIsString($check($value), (string) json_encode($value));
        }
    }

    public function test_the_check_of_the_bands_takes_the_most_bands_and_refuses_one_more(): void
    {
        $check = PeopleSettings::checks()[PeopleSettings::AGE_BANDS];

        $this->assertNull($check(range(0, AgeLineSettings::MOST - 1)));
        $this->assertSame('You can set at most 20 age groups. Remove one before you add another.', $check(range(0, AgeLineSettings::MOST)));
    }

    public function test_a_leap_day_birthday_comes_on_the_first_of_march(): void
    {
        $year = (int) $this->fifteenth->format('Y') - 20;
        $year -= $year % 4;
        $person = new Person(['name' => 'Leap Day', 'date_of_birth' => sprintf('%04d-02-29', $year)]);
        $eighteenth = $year + 18;

        $this->assertSame(17, $this->ages->getAgeOnDate($person, new \DateTimeImmutable(sprintf('%04d-02-28 12:00:00', $eighteenth), new \DateTimeZone('UTC'))));
        $this->assertSame(18, $this->ages->getAgeOnDate($person, new \DateTimeImmutable(sprintf('%04d-03-01 12:00:00', $eighteenth), new \DateTimeZone('UTC'))));
    }

    /**
     * A person, never saved, born on a day.
     *
     * @param  CarbonImmutable  $day  The day.
     */
    private function born(CarbonImmutable $day): Person
    {
        return new Person(['name' => 'Aged Person', 'date_of_birth' => $day->format('Y-m-d')]);
    }

    /**
     * Set the clock.
     *
     * @param  CarbonImmutable  $moment  The moment.
     */
    private function now(CarbonImmutable $moment): void
    {
        CarbonImmutable::setTestNow($moment);
    }
}
