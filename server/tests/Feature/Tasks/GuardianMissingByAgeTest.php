<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\TaskListKey;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\People\NewPerson;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;

/**
 * The guardian missing task list reads who is under 18 as the one place that decides it (docs/design.md
 * QUE-3, AGE-8, AGE-9, AGR-8): a member under 18 by the date of birth, by the age saved on them, or by the
 * band a plan added them as, is listed while no guardian is tied to them, and not once one is. A member
 * who is an adult by those, or whose age is not on record at all, is not listed. On 29 February a
 * member born on 1 March eighteen years before is 17, and listed. The full set, since the
 * task list's reach decides who may act on a child's record.
 */
final class GuardianMissingByAgeTest extends TasksTestCase
{
    public function test_a_member_under_18_by_each_way_is_listed_only_while_no_guardian_is_tied(): void
    {
        $worker = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $this->manager()['headers']);
        $young = [
            'by the date of birth' => $this->member($this->people->person(13)),
            'by the age they stated' => $this->member($this->stated($this->noAge(), 'under18')),
            'by the band a plan added them as' => $this->member($this->onPlan($this->noAge(), 0)),
        ];
        $notYoung = [
            'an adult by the date of birth' => $this->member($this->people->person(30)),
            'stated an adult' => $this->member($this->stated($this->noAge(), 'adult')),
            'added to a plan as an adult' => $this->member($this->onPlan($this->noAge(), 18)),
            'no age on record' => $this->member($this->noAge()),
        ];

        $listed = $this->itemsOf(TaskListKey::GuardianMissing, $worker['headers']);
        foreach ($young as $what => $person) {
            $this->assertArrayHasKey($person->public_id, $listed, $what);
        }
        foreach ($notYoung as $what => $person) {
            $this->assertArrayNotHasKey($person->public_id, $listed, $what);
        }

        foreach ($young as $person) {
            $this->addGuardian($person);
        }
        $listed = $this->itemsOf(TaskListKey::GuardianMissing, $worker['headers']);
        foreach ($young as $what => $person) {
            $this->assertArrayNotHasKey($person->public_id, $listed, $what.', once a guardian is tied');
        }
    }

    public function test_on_29_february_a_member_born_on_1_march_eighteen_years_before_is_listed(): void
    {
        $year = (int) CarbonImmutable::now()->format('Y');
        while (! checkdate(2, 29, $year)) {
            $year++;
        }
        $zone = $this->app->make(PersonAges::class)->today()->getTimezone();
        $this->travelTo(CarbonImmutable::create($year, 2, 29, 12, 0, 0, $zone));
        $worker = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $this->manager()['headers']);
        $born = CarbonImmutable::create($year - 18, 3, 1, 0, 0, 0, 'UTC');
        $this->assertInstanceOf(CarbonImmutable::class, $born);
        $seventeen = $this->member($this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(4)), dateOfBirth: $born)));
        $eighteen = $this->member($this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(4)), dateOfBirth: $born->subDay())));

        $listed = $this->itemsOf(TaskListKey::GuardianMissing, $worker['headers']);

        $this->assertArrayHasKey($seventeen->public_id, $listed);
        $this->assertArrayNotHasKey($eighteen->public_id, $listed, 'Born on 28 February, they turned 18 the day before.');
    }

    /**
     * A person made a member in good standing by a membership of their own.
     *
     * @param  Person  $person  The person.
     */
    private function member(Person $person): Person
    {
        $this->app->make(MembershipFixture::class)->inGoodStanding(null, $person);

        return $person;
    }

    /**
     * A person with no date of birth.
     */
    private function noAge(): Person
    {
        return $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(4))));
    }

    /**
     * A person with an age stated, saved on the record through its audited model.
     *
     * @param  Person  $person  The person.
     * @param  string  $statedAge  `adult` or `under18`.
     */
    private function stated(Person $person, string $statedAge): Person
    {
        DB::transaction(static function () use ($person, $statedAge): void {
            $person->setAttribute('stated_age', $statedAge);
            $person->save();
        });

        return $person->refresh();
    }

    /**
     * A person added in an age band to the plan's household of a new payer, who is no guardian of theirs.
     *
     * @param  Person  $person  The person.
     * @param  int  $ageBand  The age the band starts at.
     */
    private function onPlan(Person $person, int $ageBand): Person
    {
        $payer = $this->people->person(40);
        $households = $this->app->make(HouseholdRepository::class);
        $household = $households->create($payer);
        $this->assertInstanceOf(Household::class, $household);
        $this->assertTrue($households->addToPlan($household, $person, $ageBand, ActedBy::person($payer)));

        return $person;
    }
}
