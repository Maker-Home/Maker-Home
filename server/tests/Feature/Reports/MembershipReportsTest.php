<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipWriter;
use App\Jobs\Reports\RunHeavyReport;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\Board\BoardSummaryReport;
use App\Services\Reports\ReportDefinitions;
use App\Support\Memberships\NewMembership;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * The reports of membership (docs/design.md REP-4, REP-1, REP-2, MEM-6, MEM-17), run through the engine as
 * a client runs them, the heavy ones worked by their job: the joins and departures of each month, a month
 * of them the board summary's figures for it, since both count in one place; how long members stay, each
 * member in good standing by the length of their unbroken run, every band given; and the memberships that
 * lapsed in a period, with whether each holder is a member again. Each reads the same statements for more
 * people as for fewer. Since other tests of the run leave people of their own, the counts of everyone are
 * read before and after a test's own people are made, and a row about a person is looked for by its id.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class MembershipReportsTest extends ReportsTestCase
{
    /** What a reader of the reports of membership holds. */
    private const array READER = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView];

    /** How many people the memberships' reports read together. */
    private const int BATCH = 500;

    #[Group('slow')]
    public function test_joins_and_departures_give_a_row_for_each_month_and_a_month_gives_the_board_summary_s_figures(): void
    {
        $first = CarbonImmutable::parse($this->days()->today())->startOfMonth()->subMonthsNoOverflow(2);
        $second = $first->addMonthNoOverflow();
        $period = ['from' => $first->format('Y-m-d'), 'to' => $second->endOfMonth()->format('Y-m-d')];
        [, $reader] = $this->signedIn(self::READER);
        $was = $this->cellsOf($this->runHeavy('joinsAndDepartures', $period, $reader));
        $plan = $this->fixture->plan(graceDays: 3);
        $this->paid($plan, $first->addDays(4)->format('Y-m-d'), $this->fixture->day(30));
        $this->paid($plan, $this->fixture->day(-400), $first->endOfMonth()->format('Y-m-d'));

        $now = $this->cellsOf($this->runHeavy('joinsAndDepartures', $period, $reader));
        $board = $this->cellsOf($this->runHeavy('boardSummary', ['from' => $second->format('Y-m-d'), 'to' => $period['to']], $reader));

        $this->assertSame([$first->format('Y-m'), $second->format('Y-m')], array_column($now, 'month'));
        $change = static fn (int $month, string $column): int => (int) $now[$month][$column] - (int) $was[$month][$column];
        $this->assertSame([1, 1, 0, 2], [$change(0, 'membersAtStart'), $change(0, 'joins'), $change(0, 'departures'), $change(0, 'membersAtEnd')], 'One joined in the first month; the other was a member through it, in grace at its end.');
        $this->assertSame([0, 1, -1, 1], [$change(1, 'joins'), $change(1, 'departures'), $change(1, 'netChange'), $change(1, 'membersAtEnd')], 'The one in grace lapsed in the second.');
        $this->assertSame($now[0]['membersAtEnd'], $now[1]['membersAtStart'], 'A month starts with the members the one before ended with.');
        $lines = [];
        $members = 0;
        foreach ($board as $cells) {
            if ($cells['section'] === BoardSummaryReport::MEMBERS && $cells['period'] === BoardSummaryReport::THIS_PERIOD) {
                $lines[(string) $cells['line']] = $cells['members'];
                $members += in_array($cells['line'], ['Joins', 'Departures', 'Net change'], true) ? 0 : (int) $cells['members'];
            }
        }
        $this->assertSame([$now[1]['joins'], $now[1]['departures'], $now[1]['netChange'], $now[1]['membersAtEnd']], [$lines['Joins'], $lines['Departures'], $lines['Net change'], $members], 'The board summary of the month gives the same figures.');
    }

    #[Group('slow')]
    public function test_how_long_members_stay_counts_each_member_by_band_and_plan_and_a_day_in_grace_keeps_the_run(): void
    {
        $plan = $this->fixture->plan();
        $this->paid($plan, $this->fixture->day(-400), $this->fixture->day(20));
        $this->paid($plan, $this->fixture->day(-100), $this->fixture->day(20));
        $recovered = $this->paid($plan, $this->fixture->day(-400), $this->fixture->day(-50));
        $this->paid($plan, $this->fixture->day(-45), $this->fixture->day(20), $recovered->person_id);
        $this->paid($plan, $this->fixture->day(-33), $this->fixture->day(-3));
        $this->paid($plan, $this->fixture->day(-200), $this->fixture->day(-150));
        [, $reader] = $this->signedIn(self::READER);

        $rows = array_values(array_filter($this->cellsOf($this->runHeavy('membershipLength', ['on' => $this->days()->today()], $reader)), static fn (array $cells): bool => $cells['plan'] === $plan->name));

        $this->assertSame([
            ['length' => 'Under 3 months', 'plan' => $plan->name, 'members' => 1],
            ['length' => '3 to 6 months', 'plan' => $plan->name, 'members' => 1],
            ['length' => '6 to 12 months', 'plan' => $plan->name, 'members' => 0],
            ['length' => '1 to 2 years', 'plan' => $plan->name, 'members' => 2],
            ['length' => '2 to 5 years', 'plan' => $plan->name, 'members' => 0],
            ['length' => '5 years or more', 'plan' => $plan->name, 'members' => 0],
        ], $rows, 'Every band is given; a payment that failed and was paid in grace keeps the whole length; one in grace on the day is counted; one lapsed is not.');
    }

    #[Group('slow')]
    public function test_how_long_members_stay_adds_up_to_the_members_at_the_end_of_the_day(): void
    {
        $plan = $this->fixture->plan();
        $this->paid($plan, $this->fixture->day(-400), $this->fixture->day(20));
        $this->paid($plan, $this->fixture->day(-33), $this->fixture->day(-3));
        [, $reader] = $this->signedIn(self::READER);
        $day = $this->fixture->day(-1);

        $length = $this->cellsOf($this->runHeavy('membershipLength', ['on' => $day], $reader));
        $months = $this->cellsOf($this->runHeavy('joinsAndDepartures', ['from' => $day, 'to' => $day], $reader));

        $this->assertSame($months[0]['membersAtEnd'], array_sum(array_map(static fn (array $cells): int => (int) $cells['members'], $length)), 'Both count members in one place.');
    }

    public function test_lapsed_members_gives_each_lapse_of_the_period_and_whether_its_holder_is_back(): void
    {
        $plan = $this->fixture->plan(graceDays: 5);
        $back = $this->paid($plan, $this->fixture->day(-50), $this->fixture->day(-20));
        $this->assertInstanceOf(Membership::class, $this->paid($this->fixture->plan(), $this->fixture->day(-5), $this->fixture->day(20), $back->person_id));
        $gone = $this->paid($plan, $this->fixture->day(-50), $this->fixture->day(-20));
        $before = $this->paid($plan, $this->fixture->day(-90), $this->fixture->day(-60));
        [, $reader] = $this->signedIn(self::READER);

        $response = $this->callOperation('POST', '/api/v1/reports/lapsedMembers/runs', ['from' => $this->fixture->day(-30), 'to' => $this->days()->today()], $reader)->assertStatus(202);
        $this->assertRespondsAsDeclared($response);
        $this->assertSame('done', $response->json('state'), 'It is light.');
        $rows = [];
        foreach ((array) $response->json('result.rows') as $row) {
            $rows[(string) $row['personId']][] = array_column((array) $row['cells'], 'value', 'column');
        }

        $expected = fn (Person $person, bool $isBack): array => [['displayName' => $person->display_name, 'plan' => $plan->name, 'lastDayPaid' => $this->fixture->day(-20), 'lapsedOn' => $this->fixture->day(-14), 'backAsMember' => $isBack]];
        $this->assertSame($expected($this->holderOf($back), true), $rows[$this->holderOf($back)->public_id] ?? null, 'Lapsed the day after its grace ended, and a member again by another membership.');
        $this->assertSame($expected($this->holderOf($gone), false), $rows[$this->holderOf($gone)->public_id] ?? null);
        $this->assertArrayNotHasKey($this->holderOf($before)->public_id, $rows, 'A lapse before the period is not in it.');
    }

    #[Group('slow')]
    public function test_each_report_of_membership_reads_the_same_statements_for_more_people(): void
    {
        $this->keepInOneBatch(6);
        $plan = $this->fixture->plan(graceDays: 5);
        $this->paid($plan, $this->fixture->day(-50), $this->fixture->day(-20));
        $this->paid($plan, $this->fixture->day(-100), $this->fixture->day(20));
        $definitions = $this->app->make(ReportDefinitions::class);
        $query = new ReportQuery($this->fixture->day(-30), $this->days()->today(), $this->days()->now());
        $counts = [];
        foreach (['joinsAndDepartures', 'membershipLength', 'lapsedMembers'] as $key) {
            $definition = $definitions->find($key);
            $this->assertNotNull($definition);
            // A first run reads once what the process keeps after it.
            $definition->rows($query, 10_000);
            $counts[$key] = $this->statementsOf(static fn (): array => $definition->rows($query, 10_000));
        }
        foreach (range(1, 2) as $more) {
            $this->paid($plan, $this->fixture->day(-50), $this->fixture->day(-20));
            $this->paid($plan, $this->fixture->day(-100), $this->fixture->day(20));
        }

        foreach ($counts as $key => $count) {
            $definition = $definitions->find($key);
            $this->assertNotNull($definition);
            $this->assertSame($count, $this->statementsOf(static fn (): array => $definition->rows($query, 10_000)), $key.': more members take no read of their own.');
        }
    }

    /**
     * A membership of a person on a plan, with one paid span.
     *
     * @param  Plan  $plan  The plan.
     * @param  string  $from  The span's first day, `Y-m-d`.
     * @param  string  $through  Its last paid day, `Y-m-d`.
     * @param  ?int  $holderKey  Who holds it, by row key; a new person when null.
     */
    private function paid(Plan $plan, string $from, string $through, ?int $holderKey = null): Membership
    {
        $holder = $holderKey === null ? $this->people->person() : $this->stored(Person::class)->whereKey($holderKey)->firstOrFail();
        $this->assertInstanceOf(Person::class, $holder);
        $memberships = $this->app->make(MembershipRepository::class);
        $membership = $memberships->create(new NewMembership($holder, $plan));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertInstanceOf(MembershipPeriod::class, $memberships->recordPeriod($membership, $from, $through, MembershipWriter::Payment));

        return $membership;
    }

    /**
     * A membership's holder.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): Person
    {
        $holder = $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail();
        $this->assertInstanceOf(Person::class, $holder);

        return $holder;
    }

    /**
     * Make people until some more can be made without the people on file filling another batch, so a
     * count of statements before and after them reads the same batches.
     *
     * @param  int  $more  How many people the test will make.
     */
    private function keepInOneBatch(int $more): void
    {
        while (($this->stored(Person::class)->whereNull('merged_into_person_id')->count() % self::BATCH) + $more >= self::BATCH) {
            $this->people->person();
        }
    }

    /**
     * Run a heavy report, worked by its job as a worker would, and read it once it is done.
     *
     * @param  string  $key  The report.
     * @param  array<string, string>  $days  The period or the day.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runHeavy(string $key, array $days, array $headers): TestResponse
    {
        $started = $this->callOperation('POST', '/api/v1/reports/'.$key.'/runs', $days, $headers)->assertStatus(202);
        $this->assertRespondsAsDeclared($started);
        $this->assertSame('waiting', $started->json('state'), 'It is heavy.');
        $runId = (string) $started->json('id');
        $this->app->call([new RunHeavyReport($runId, 100), 'handle']);
        $read = $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $headers)->assertStatus(200);
        $this->assertRespondsAsDeclared($read);
        $this->assertSame('done', $read->json('state'));
        $this->assertSame([null], array_values(array_unique(array_column((array) $read->json('result.rows'), 'personId'))), 'Its rows name nobody.');

        return $read;
    }

    /**
     * A run's rows, each its cells by column.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return list<array<string, mixed>>
     */
    private function cellsOf(TestResponse $response): array
    {
        return array_map(static fn (array $row): array => array_column((array) $row['cells'], 'value', 'column'), array_values((array) $response->json('result.rows')));
    }

    /**
     * How many statements a piece of work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * The days as the organization counts them.
     */
    private function days(): MembershipDays
    {
        return $this->app->make(MembershipDays::class);
    }
}
