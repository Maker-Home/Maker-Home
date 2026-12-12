<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Services\Memberships\ContinuousStanding;
use App\Support\ActedBy;
use App\Support\Memberships\NewMembership;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The voting roll (docs/design.md MEM-17, VOT-2, REP-1): each person a membership covers on a day, who
 * may vote, being in good standing that day, and who may stand, being in good standing every day of the
 * months before it, worked out from the periods on record. A day counts when a period covers it, so a gap
 * breaks the run, a renewal recorded from the day after the last one does not, days in grace do not
 * count, and a suspension does not count. Each person of a household is covered by their place in it.
 */
final class VotingRollReportTest extends ReportsTestCase
{
    public function test_a_gap_breaks_the_run_and_a_renewal_from_the_day_after_does_not(): void
    {
        $gap = $this->member([[-300, -150], [-120, 20]]);
        $renewed = $this->member([[-300, -150], [-149, 20]]);
        $inGrace = $this->member([[-300, -150], [-140, 20]]);
        $lapsed = $this->member([[-300, -30]]);

        $since = $this->app->make(ContinuousStanding::class)->goodSince([$gap->id, $renewed->id, $inGrace->id, $lapsed->id], $this->fixture->day(0));

        $this->assertSame($this->fixture->day(-120), $since[$gap->id], 'A gap past grace breaks the run.');
        $this->assertSame($this->fixture->day(-300), $since[$renewed->id], 'A renewal paid late and recorded from the day after the last one leaves no gap.');
        $this->assertSame($this->fixture->day(-140), $since[$inGrace->id], 'Days in grace do not count.');
        $this->assertNull($since[$lapsed->id], 'Not in good standing on the day.');
    }

    public function test_each_person_of_a_household_is_in_good_standing_from_their_place_in_it(): void
    {
        $payer = $this->people->person();
        $adult = $this->people->person();
        $households = $this->app->make(HouseholdRepository::class);
        $household = $households->create($payer, $this->fixture->day(-300));
        $this->assertInstanceOf(Household::class, $household);
        $this->assertTrue($households->add($household, $adult, $this->fixture->day(-100)));
        $membership = $this->app->make(MembershipRepository::class)->create(new NewMembership($payer, $this->fixture->plan(4), household: $household));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertInstanceOf(MembershipPeriod::class, $this->app->make(MembershipRepository::class)->recordPeriod($membership, $this->fixture->day(-250), $this->fixture->day(20), MembershipWriter::Payment));
        $standing = $this->app->make(ContinuousStanding::class);

        $covered = $standing->coveredOn($this->fixture->day(0));
        $since = $standing->goodSince([$payer->id, $adult->id], $this->fixture->day(0));

        $this->assertSame($membership->id, ($covered[$payer->id] ?? null)?->id);
        $this->assertSame($membership->id, ($covered[$adult->id] ?? null)?->id, 'The household\'s membership covers each person in it.');
        $this->assertSame($this->fixture->day(-250), $since[$payer->id]);
        $this->assertSame($this->fixture->day(-100), $since[$adult->id], 'From the day their place began.');
        $this->assertArrayNotHasKey($adult->id, $standing->coveredOn($this->fixture->day(-101)), 'Before their place, nobody covered them.');
    }

    public function test_a_suspension_breaks_the_run(): void
    {
        $person = $this->member([[-300, 60]]);
        $admin = $this->people->person();
        $suspensions = $this->app->make(SuspensionRepository::class);
        $this->assertInstanceOf(Suspension::class, $suspensions->suspend($person, 'A sample reason.', ActedBy::person($admin)));
        $standing = $this->app->make(ContinuousStanding::class);
        $this->assertNull($standing->goodSince([$person->id], $this->fixture->day(0))[$person->id], 'Suspended today, not in good standing today.');

        $this->travel(2)->days();
        $this->assertTrue($suspensions->reinstate($person, ActedBy::person($admin)));

        $this->assertSame($this->fixture->day(0), $standing->goodSince([$person->id], $this->fixture->day(0))[$person->id], 'The run begins after the last day suspended.');
        $this->assertSame($this->fixture->day(-302), $standing->goodSince([$person->id], $this->fixture->day(-3))[$person->id], 'Before it, the run is whole.');
    }

    public function test_the_roll_for_a_past_day_says_who_may_vote_and_who_may_stand(): void
    {
        $long = $this->member([[-400, 20]]);
        $short = $this->member([[-100, 20]]);
        $lapsedSince = $this->member([[-400, -40]]);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::MembersPersonView]);
        $on = $this->fixture->day(-10);

        $sixMonths = $this->rowsOf($this->callOperation('POST', '/api/v1/reports/votingRoll/runs', ['on' => $on], $admin));
        $twoMonths = $this->rowsOf($this->callOperation('POST', '/api/v1/reports/votingRoll/runs', ['on' => $on, 'parameters' => ['months' => '2']], $admin));

        $this->assertSame([$long->display_name, true, true, $this->fixture->day(-400)], $this->cellsOf($sixMonths, $long));
        $this->assertSame([$short->display_name, true, false, $this->fixture->day(-100)], $this->cellsOf($sixMonths, $short), 'Under six months, they may vote and not stand.');
        $this->assertSame([$short->display_name, true, true, $this->fixture->day(-100)], $this->cellsOf($twoMonths, $short), 'Two months is enough where the run asks two.');
        $this->assertArrayNotHasKey($lapsedSince->public_id, $sixMonths, 'A person no membership covers on the day is not on the roll.');
        $this->callOperation('POST', '/api/v1/reports/votingRoll/runs', ['on' => $on, 'parameters' => ['months' => '0']], $admin)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    /**
     * A person who holds a membership of their own with the paid periods given, each its first and last
     * day counted from today.
     *
     * @param  list<array{0: int, 1: int}>  $periods  The periods.
     */
    private function member(array $periods): Person
    {
        $person = $this->people->person();
        $membership = $this->app->make(MembershipRepository::class)->create(new NewMembership($person, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $membership);
        foreach ($periods as [$from, $through]) {
            $this->assertInstanceOf(MembershipPeriod::class, $this->app->make(MembershipRepository::class)->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Payment));
        }

        return $person;
    }

    /**
     * The rows of a run, by the id of each row's person.
     *
     * @param  TestResponse<Response>  $response  The run's answer.
     * @return array<string, array<string, mixed>>
     */
    private function rowsOf(TestResponse $response): array
    {
        $response->assertStatus(202);
        $this->assertAnswersAsDeclared($response);
        $rows = [];
        foreach ((array) $response->json('result.rows') as $row) {
            $rows[(string) $row['personId']] = array_column($row['cells'], 'value', 'column');
        }

        return $rows;
    }

    /**
     * A person's cells: name, may vote, may stand, and in good standing since.
     *
     * @param  array<string, array<string, mixed>>  $rows  The rows, by person.
     * @param  Person  $person  The person.
     * @return list<mixed>
     */
    private function cellsOf(array $rows, Person $person): array
    {
        $cells = $rows[$person->public_id] ?? [];

        return [$cells['name'] ?? null, $cells['mayVote'] ?? null, $cells['mayStand'] ?? null, $cells['inGoodStandingSince'] ?? null];
    }
}
