<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\Households;
use App\Contracts\People\Suspensions;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\Standing;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPause;
use App\Models\Memberships\Plan;
use App\Models\Memberships\PlanGracePeriod;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\PlanService;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\PlanChange;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Standing is derived for any moment from the dates, the pauses, the plan's grace period and the
 * suspensions, through the clock, each as it held on the day asked about, and nothing stores it
 * (docs/design.md MEM-6, MEM-8, MEM-10, MEM-2, MEM-17, P6).
 */
final class StandingTest extends MembershipsTestCase
{
    private MembershipStandings $standings;

    private Memberships $memberships;

    private MembershipDays $days;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->standings = $this->app->make(MembershipStandings::class);
        $this->memberships = $this->app->make(Memberships::class);
        $this->days = $this->app->make(MembershipDays::class);
    }

    public function test_each_boundary_day_answers_the_same_by_the_clock_moved_and_asked_from_today_and_nothing_is_stored(): void
    {
        $person = $this->people->person();
        $membership = $this->paid($person, 0, 30, 14);
        $entries = $this->auditEntries();
        $row = (array) DB::table('memberships')->where('id', $membership->id)->first();
        $boundaries = [
            -1 => Standing::Pending,
            0 => Standing::Good,
            30 => Standing::Good,
            31 => Standing::Grace,
            44 => Standing::Grace,
            45 => Standing::Lapsed,
        ];

        foreach ($boundaries as $offset => $expected) {
            $this->assertSame($expected, $this->standings->membershipAt($membership, $this->noonOn($offset)), "Asked from today about day {$offset}.");
            $this->assertSame($expected, $this->standings->personOn($person, $this->fixture->day($offset))->standing, "The person on day {$offset}.");
        }
        $start = CarbonImmutable::now();
        foreach ($boundaries as $offset => $expected) {
            $this->travelTo($start->addDays($offset));
            $this->assertSame($expected, $this->standings->membershipAt($membership, $this->days->now()), "With the clock on day {$offset}.");
            $this->assertSame($expected, $this->standings->personNow($person)->standing);
        }

        $this->assertSame($entries, $this->auditEntries(), 'Asking for standing writes nothing.');
        $this->assertSame($row, (array) DB::table('memberships')->where('id', $membership->id)->first());
        foreach (['memberships', 'membership_periods', 'membership_pauses', 'plans'] as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertDoesNotMatchRegularExpression('/(standing|grace_state|lapsed|is_paused|status|started_on|paid_until)/', $column, "{$table}.{$column}");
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

        $this->assertSame(Standing::Lapsed, $this->standings->membershipAt($membership, $earlyMorning));
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, 'America/New_York');
        $this->assertSame(Standing::Good, $this->standings->membershipAt($membership, $earlyMorning), 'At three in the morning UTC it is still the last paid day in New York.');
    }

    public function test_a_pause_inside_a_period_pauses_its_days_alone_and_resumes_by_itself_or_on_request(): void
    {
        $membership = $this->paid($this->people->person(), 0, 30, 14);
        $byItself = $this->memberships->pause($membership, $this->fixture->day(5), $this->fixture->day(10), 'Away for a while.', $this->people->person());
        $this->assertInstanceOf(MembershipPause::class, $byItself);

        $this->assertSame(Standing::Good, $this->standings->membershipAt($membership, $this->noonOn(4)));
        $this->assertSame(Standing::Paused, $this->standings->membershipAt($membership, $this->noonOn(5)));
        $this->assertSame(Standing::Paused, $this->standings->membershipAt($membership, $this->noonOn(9)));
        $this->assertSame(Standing::Good, $this->standings->membershipAt($membership, $this->noonOn(10)));
        $this->assertSame(Standing::Grace, $this->standings->membershipAt($membership, $this->noonOn(31)), 'A pause moves no paid day.');

        $onRequest = $this->memberships->pause($membership, $this->fixture->day(20), null, 'Until further notice.', null);
        $this->assertInstanceOf(MembershipPause::class, $onRequest);
        $this->assertSame(Standing::Paused, $this->standings->membershipAt($membership, $this->noonOn(200)));
        $this->assertTrue($this->memberships->resume($onRequest, $this->fixture->day(25)));
        $this->assertSame(Standing::Paused, $this->standings->membershipAt($membership, $this->noonOn(24)));
        $this->assertSame(Standing::Good, $this->standings->membershipAt($membership, $this->noonOn(25)));
        $this->assertTrue($this->memberships->resume($onRequest, $this->fixture->day(28)), 'A pause already resumed is left as it is.');
        $this->assertSame($this->fixture->day(25), $this->stored(MembershipPause::class)->whereKey($onRequest->id)->firstOrFail()->resumes_on);
    }

    public function test_a_suspension_over_a_paid_period_suspends_while_it_holds_and_lifting_it_restores_the_standing(): void
    {
        $person = $this->people->person();
        $membership = $this->paid($person, -10, 30, 14);
        $suspensions = $this->app->make(Suspensions::class);
        $suspended = $suspensions->suspend($person, 'For the test.', $this->people->person());
        $this->assertNotInstanceOf(Refusal::class, $suspended);
        $during = $this->days->now();

        $this->assertSame(Standing::Suspended, $this->standings->membershipAt($membership, $during));
        $this->assertSame(Standing::Suspended, $this->standings->personNow($person)->standing);
        $this->assertSame(Standing::Good, $this->standings->membershipAt($membership, $this->noonOn(-1)), 'Before the suspension it was good.');

        $this->travel(1)->hours();
        $suspensions->reinstate($person, $this->people->person());

        $this->assertSame(Standing::Good, $this->standings->personNow($person)->standing);
        $this->assertSame(Standing::Suspended, $this->standings->membershipAt($membership, $during), 'The past keeps its suspension.');
    }

    public function test_a_family_membership_covers_each_of_its_household_and_nobody_else(): void
    {
        ['membership' => $membership, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->fixture->family();
        $outsider = $this->people->person();

        foreach ([$payer, $adult, $minor] as $covered) {
            $standing = $this->standings->personNow($covered);
            $this->assertSame(Standing::Good, $standing->standing);
            $this->assertSame($membership->id, $standing->membership?->id);
        }
        $this->assertTrue($this->standings->personNow($outsider)->isNone());
        $this->assertNull($this->standings->personNow($outsider)->membership);
        $this->assertSame($payer->id, $membership->payer_person_id);
    }

    public function test_a_family_membership_covers_a_person_on_the_days_they_were_in_the_household_and_no_others(): void
    {
        ['membership' => $membership, 'household' => $household, 'adult' => $leaver] = $this->fixture->family();
        $households = $this->app->make(Households::class);
        $joiner = $this->people->person();
        $start = CarbonImmutable::now();

        $this->travelTo($start->addDays(3));
        $this->assertTrue($households->remove($household, $leaver));
        $this->assertTrue($households->add($household, $joiner));

        $this->assertSame(Standing::Good, $this->standings->personOn($leaver, $this->fixture->day(-3))->standing, 'Covered on the days they were in it.');
        $this->assertSame($membership->id, $this->standings->personOn($leaver, $this->fixture->day(0))->membership?->id, 'The day they left is a day in it.');
        $this->assertTrue($this->standings->personOn($leaver, $this->fixture->day(1))->isNone(), 'Not covered after they left.');
        $this->assertTrue($this->standings->personOn($joiner, $this->fixture->day(-1))->isNone(), 'Not covered before they joined.');
        $this->assertSame(Standing::Good, $this->standings->personOn($joiner, $this->fixture->day(0))->standing);
        $this->assertSame(Standing::Good, $this->standings->personNow($joiner)->standing);
    }

    public function test_a_holder_who_left_the_household_their_membership_covers_stands_the_same_alone_and_in_a_list(): void
    {
        ['household' => $household, 'payer' => $holder, 'adult' => $stays] = $this->fixture->family();
        $households = $this->app->make(Households::class);
        $this->travelTo(CarbonImmutable::now()->addDays(3));
        $this->assertTrue($households->changePayer($household, $stays));
        $this->assertTrue($households->remove($household, $holder));
        $this->travelTo(CarbonImmutable::now()->addDay());

        $alone = [$holder->id => $this->standings->personNow($holder)->standing, $stays->id => $this->standings->personNow($stays)->standing];
        $listed = $this->standings->peopleNow([$holder, $stays]);

        $this->assertNull($alone[$holder->id], 'A membership that covers a household reaches its holder only through their place in it.');
        $this->assertSame(Standing::Good, $alone[$stays->id]);
        $this->assertSame($alone, $listed, "A list derives each person's standing by the one rule a person's own read uses.");
    }

    public function test_a_past_day_reads_the_grace_period_that_held_on_it(): void
    {
        $person = $this->people->person();
        $membership = $this->paid($person, -40, -20, 30);
        $plan = $this->stored(Plan::class)->whereKey($membership->plan_id)->firstOrFail();
        $before = $this->standings->membershipAt($membership, $this->noonOn(-1));

        $this->assertInstanceOf(Plan::class, $this->app->make(PlanService::class)->change($plan, new PlanChange(gracePeriodSeconds: 0)));

        $this->assertSame(Standing::Grace, $before);
        $this->assertSame(Standing::Grace, $this->standings->membershipAt($membership, $this->noonOn(-1)), 'Yesterday the plan still gave thirty days.');
        $this->assertSame(Standing::Lapsed, $this->standings->membershipAt($membership, $this->noonOn(0)), 'From today it gives none.');
        $kept = $this->stored(PlanGracePeriod::class)->where('plan_id', $plan->id)->sole();
        $this->assertSame([30 * Plan::SECONDS_A_DAY, $this->fixture->day(0)], [$kept->grace_period_seconds, $kept->applies_from]);
        $this->assertSame($this->fixture->day(0), $this->stored(Plan::class)->whereKey($plan->id)->firstOrFail()->grace_applies_from);
    }

    public function test_a_person_takes_the_best_standing_of_their_memberships_and_a_suspended_person_with_none_is_suspended(): void
    {
        $person = $this->people->person();
        $this->fixture->lapsed();
        $lapsed = $this->paid($person, -60, -30, 14);
        $this->assertSame(Standing::Lapsed, $this->standings->personNow($person)->standing);
        $good = $this->paid($person, -5, 25, 14);

        $this->assertSame(Standing::Good, $this->standings->personNow($person)->standing);
        $this->assertSame($good->id, $this->standings->personNow($person)->membership?->id);
        $this->assertNotSame($good->id, $lapsed->id);

        $nobody = $this->people->suspended();
        $this->assertSame(Standing::Suspended, $this->standings->personNow($nobody)->standing);
        $this->assertNull($this->standings->personNow($nobody)->membership);
    }

    public function test_the_grace_period_counts_a_part_of_a_day_as_a_day(): void
    {
        $plan = $this->fixture->plan(1, 0);
        $membership = $this->open($this->people->person(), $plan);
        $this->memberships->recordPeriod($membership, $this->fixture->day(0), $this->fixture->day(10), MembershipWriter::Payment);
        $this->app->make(PlanService::class)->change($plan, new PlanChange(gracePeriodSeconds: 1));

        $this->assertSame(Standing::Grace, $this->standings->membershipAt($membership, $this->noonOn(11)));
        $this->assertSame(Standing::Lapsed, $this->standings->membershipAt($membership, $this->noonOn(12)));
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
        $membership = $this->memberships->open(new NewMembership($person, $plan));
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
