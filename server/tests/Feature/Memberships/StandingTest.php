<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\Memberships\PlanGracePeriod;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\PlanService;
use App\Support\ActedBy;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\PlanChange;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Standing is derived for any moment from the dates, the plan's grace period and the suspensions,
 * through the clock, each as it held on the day asked about, and nothing stores it (docs/design.md
 * MEM-6, MEM-10, MEM-2, MEM-17, P6).
 */
final class StandingTest extends MembershipsTestCase
{
    private MembershipStatuses $statuses;

    private MembershipRepository $memberships;

    private MembershipDays $days;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->statuses = $this->app->make(MembershipStatuses::class);
        $this->memberships = $this->app->make(MembershipRepository::class);
        $this->days = $this->app->make(MembershipDays::class);
    }

    public function test_each_boundary_day_answers_the_same_by_the_clock_moved_and_asked_from_today_and_nothing_is_stored(): void
    {
        $person = $this->people->person();
        $membership = $this->paid($person, 0, 30, 14);
        $entries = $this->auditEntries();
        $row = (array) DB::table('memberships')->where('id', $membership->id)->first();
        $boundaries = [
            -1 => MembershipStatus::Pending,
            0 => MembershipStatus::Good,
            30 => MembershipStatus::Good,
            31 => MembershipStatus::Grace,
            44 => MembershipStatus::Grace,
            45 => MembershipStatus::Lapsed,
        ];

        foreach ($boundaries as $offset => $expected) {
            $this->assertSame($expected, $this->statuses->getMembershipStatusAt($membership, $this->noonOn($offset)), "Asked from today about day {$offset}.");
            $this->assertSame($expected, $this->statuses->getStatusOnDate($person, $this->fixture->day($offset))->status, "The person on day {$offset}.");
        }
        $start = CarbonImmutable::now();
        foreach ($boundaries as $offset => $expected) {
            $this->travelTo($start->addDays($offset));
            $this->assertSame($expected, $this->statuses->getMembershipStatusAt($membership, $this->days->now()), "With the clock on day {$offset}.");
            $this->assertSame($expected, $this->statuses->getStatusNow($person)->status);
        }

        $this->assertSame($entries, $this->auditEntries(), 'Asking for standing writes nothing.');
        $this->assertSame($row, (array) DB::table('memberships')->where('id', $membership->id)->first());
        foreach (['memberships', 'membership_periods', 'plans'] as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertDoesNotMatchRegularExpression('/(standing|grace_state|lapsed|status|started_on|paid_until)/', $column, "{$table}.{$column}");
            }
        }
    }

    public function test_a_day_is_the_organizations_day(): void
    {
        $person = $this->people->person();
        $membership = $this->paid($person, 0, 30, 0);
        $firstLapsed = CarbonImmutable::createFromFormat('!Y-m-d', $this->fixture->day(31), 'UTC');
        $this->assertInstanceOf(CarbonImmutable::class, $firstLapsed);
        $earlyMorning = $firstLapsed->setTime(3, 0);

        $this->assertSame(MembershipStatus::Lapsed, $this->statuses->getMembershipStatusAt($membership, $earlyMorning));
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, 'America/New_York');
        $this->assertSame(MembershipStatus::Good, $this->statuses->getMembershipStatusAt($membership, $earlyMorning), 'At three in the morning UTC it is still the last paid day in New York.');
    }

    public function test_a_suspension_over_a_paid_period_suspends_while_it_holds_and_lifting_it_restores_the_standing(): void
    {
        $person = $this->people->person();
        $membership = $this->paid($person, -10, 30, 14);
        $suspensions = $this->app->make(SuspensionRepository::class);
        $suspended = $suspensions->suspend($person, 'For the test.', ActedBy::person($this->people->person()));
        $this->assertNotInstanceOf(Refusal::class, $suspended);
        $during = $this->days->now();

        $this->assertSame(MembershipStatus::Suspended, $this->statuses->getMembershipStatusAt($membership, $during));
        $this->assertSame(MembershipStatus::Suspended, $this->statuses->getStatusNow($person)->status);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getMembershipStatusAt($membership, $this->noonOn(-1)), 'Before the suspension it was good.');

        $this->travel(1)->hours();
        $suspensions->reinstate($person, ActedBy::person($this->people->person()));

        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($person)->status);
        $this->assertSame(MembershipStatus::Suspended, $this->statuses->getMembershipStatusAt($membership, $during), 'The past keeps its suspension.');
    }

    public function test_a_family_membership_covers_each_of_its_household_and_nobody_else(): void
    {
        ['membership' => $membership, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->fixture->family();
        $outsider = $this->people->person();

        foreach ([$payer, $adult, $minor] as $covered) {
            $status = $this->statuses->getStatusNow($covered);
            $this->assertSame(MembershipStatus::Good, $status->status);
            $this->assertSame($membership->id, $status->membership?->id);
        }
        $this->assertTrue($this->statuses->getStatusNow($outsider)->isNone());
        $this->assertNull($this->statuses->getStatusNow($outsider)->membership);
        $this->assertSame($payer->id, $membership->payer_person_id);
    }

    public function test_a_family_membership_covers_a_person_on_the_days_they_were_in_the_household_and_no_others(): void
    {
        ['membership' => $membership, 'household' => $household, 'adult' => $leaver] = $this->fixture->family();
        $households = $this->app->make(HouseholdRepository::class);
        $joiner = $this->people->person();
        $start = CarbonImmutable::now();

        $this->travelTo($start->addDays(3));
        $this->assertTrue($households->remove($household, $leaver));
        $this->assertTrue($households->add($household, $joiner));

        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusOnDate($leaver, $this->fixture->day(-3))->status, 'Covered on the days they were in it.');
        $this->assertSame($membership->id, $this->statuses->getStatusOnDate($leaver, $this->fixture->day(0))->membership?->id, 'The day they left is a day in it.');
        $this->assertTrue($this->statuses->getStatusOnDate($leaver, $this->fixture->day(1))->isNone(), 'Not covered after they left.');
        $this->assertTrue($this->statuses->getStatusOnDate($joiner, $this->fixture->day(-1))->isNone(), 'Not covered before they joined.');
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusOnDate($joiner, $this->fixture->day(0))->status);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($joiner)->status);
    }

    public function test_a_holder_who_left_the_household_their_membership_covers_stands_the_same_alone_and_in_a_list(): void
    {
        ['household' => $household, 'payer' => $holder, 'adult' => $stays] = $this->fixture->family();
        $households = $this->app->make(HouseholdRepository::class);
        $this->travelTo(CarbonImmutable::now()->addDays(3));
        $this->assertTrue($households->changePayer($household, $stays));
        $this->assertTrue($households->remove($household, $holder));
        $this->travelTo(CarbonImmutable::now()->addDay());

        $alone = [$holder->id => $this->statuses->getStatusNow($holder)->status, $stays->id => $this->statuses->getStatusNow($stays)->status];
        $listed = $this->statuses->getStatusesNow([$holder, $stays]);

        $this->assertNull($alone[$holder->id], 'A membership that covers a household reaches its holder only through their place in it.');
        $this->assertSame(MembershipStatus::Good, $alone[$stays->id]);
        $this->assertSame($alone, $listed, "A list derives each person's standing by the one rule a person's own read uses.");
    }

    public function test_people_at_moments_answers_each_moment_as_people_at_does_across_a_suspension_and_a_place_that_end_between_them(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $leaver, 'minor' => $minor] = $this->fixture->family();
        $households = $this->app->make(HouseholdRepository::class);
        $suspensions = $this->app->make(SuspensionRepository::class);
        $by = ActedBy::person($this->people->person());
        $start = CarbonImmutable::now();
        $this->travelTo($start->addDays(2));
        $this->assertNotInstanceOf(Refusal::class, $suspensions->suspend($minor, 'For the test.', $by, $start->addDays(6)));
        $this->travelTo($start->addDays(10));
        $this->assertTrue($households->remove($household, $leaver));
        $this->assertNotInstanceOf(Refusal::class, $suspensions->suspend($payer, 'For the test.', $by));
        $this->travelTo($start->addDays(12));
        $people = [$payer, $leaver, $minor];
        $before = $start->addDays(4);
        $after = CarbonImmutable::now();

        $together = $this->statuses->getStatusesAtMoments([['people' => $people, 'at' => $before], ['people' => $people, 'at' => $after]]);

        $this->assertSame([$this->statuses->getStatusesAt($people, $before), $this->statuses->getStatusesAt($people, $after)], $together, 'Each moment is answered as it is asked alone.');
        $this->assertSame([$payer->id => MembershipStatus::Good, $leaver->id => MembershipStatus::Good, $minor->id => MembershipStatus::Suspended], $together[0], 'Before: the minor suspended, the adult in the household.');
        $this->assertSame(MembershipStatus::Suspended, $together[1][$payer->id], 'After: the payer suspended.');
        $this->assertNull($together[1][$leaver->id], 'After: the adult has left the household.');
        $this->assertNotSame(MembershipStatus::Suspended, $together[1][$minor->id], "After: the minor's suspension has ended.");
    }

    public function test_a_past_day_reads_the_grace_period_that_held_on_it(): void
    {
        $person = $this->people->person();
        $membership = $this->paid($person, -40, -20, 30);
        $plan = $this->stored(Plan::class)->whereKey($membership->plan_id)->firstOrFail();
        $before = $this->statuses->getMembershipStatusAt($membership, $this->noonOn(-1));

        $this->assertInstanceOf(Plan::class, $this->app->make(PlanService::class)->change($plan, new PlanChange(gracePeriodSeconds: 0)));

        $this->assertSame(MembershipStatus::Grace, $before);
        $this->assertSame(MembershipStatus::Grace, $this->statuses->getMembershipStatusAt($membership, $this->noonOn(-1)), 'Yesterday the plan still gave thirty days.');
        $this->assertSame(MembershipStatus::Lapsed, $this->statuses->getMembershipStatusAt($membership, $this->noonOn(0)), 'From today it gives none.');
        $kept = $this->stored(PlanGracePeriod::class)->where('plan_id', $plan->id)->sole();
        $this->assertSame([30 * Plan::SECONDS_A_DAY, $this->fixture->day(0)], [$kept->grace_period_seconds, $kept->applies_from]);
        $this->assertSame($this->fixture->day(0), $this->stored(Plan::class)->whereKey($plan->id)->firstOrFail()->grace_applies_from);
    }

    public function test_a_person_takes_the_best_standing_of_their_memberships_and_a_suspended_person_with_none_is_suspended(): void
    {
        $person = $this->people->person();
        $this->fixture->lapsed();
        $lapsed = $this->paid($person, -60, -30, 14);
        $this->assertSame(MembershipStatus::Lapsed, $this->statuses->getStatusNow($person)->status);
        $good = $this->paid($person, -5, 25, 14);

        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($person)->status);
        $this->assertSame($good->id, $this->statuses->getStatusNow($person)->membership?->id);
        $this->assertNotSame($good->id, $lapsed->id);

        $nobody = $this->people->suspended();
        $this->assertSame(MembershipStatus::Suspended, $this->statuses->getStatusNow($nobody)->status);
        $this->assertNull($this->statuses->getStatusNow($nobody)->membership);
    }

    public function test_the_grace_period_counts_a_part_of_a_day_as_a_day(): void
    {
        $plan = $this->fixture->plan(1, 0);
        $membership = $this->open($this->people->person(), $plan);
        $this->memberships->recordPeriod($membership, $this->fixture->day(0), $this->fixture->day(10), MembershipWriter::Payment);
        $this->app->make(PlanService::class)->change($plan, new PlanChange(gracePeriodSeconds: 1));

        $this->assertSame(MembershipStatus::Grace, $this->statuses->getMembershipStatusAt($membership, $this->noonOn(11)));
        $this->assertSame(MembershipStatus::Lapsed, $this->statuses->getMembershipStatusAt($membership, $this->noonOn(12)));
    }

    /**
     * A membership of one person on a new plan, with one paid span counted in days from today.
     *
     * @param  Person  $person  The holder.
     * @param  int  $from  The first day.
     * @param  int  $through  The last paid day.
     * @param  int  $graceDays  The plan's grace period in days.
     */
    private function paid(Person $person, int $from, int $through, int $graceDays): Membership
    {
        $membership = $this->open($person, $this->fixture->plan(1, $graceDays));
        $this->assertNotInstanceOf(Refusal::class, $this->memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Payment));

        return $membership;
    }

    /**
     * Open a membership.
     *
     * @param  Person  $person  The holder.
     * @param  Plan  $plan  The plan.
     */
    private function open(Person $person, Plan $plan): Membership
    {
        $membership = $this->memberships->create(new NewMembership($person, $plan));
        $this->assertInstanceOf(Membership::class, $membership);

        return $membership;
    }

    /**
     * Noon on a day counted from today, in the organization's zone.
     *
     * @param  int  $offset  Days from today.
     */
    private function noonOn(int $offset): \DateTimeImmutable
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->fixture->day($offset), new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE)));
        $this->assertInstanceOf(\DateTimeImmutable::class, $day);

        return $day->setTime(12, 0);
    }
}
