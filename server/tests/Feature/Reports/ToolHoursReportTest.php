<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\ReportRuns\RunReportRequest;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Access\ToolSessionsTestCase;

/**
 * Tool hours (docs/design.md REP-4, ACC-9, REP-9), run through the engine as a client runs it, over
 * sessions opened by real scans at real readers: each tool's sessions, its people once each and the time
 * its sessions ran, each session's length as its own answer gives it, so one scanned off counts to its
 * end, one still open counts so far and one never ended counts to its limit; kept to an area and the areas
 * inside it; refused to a steward of some areas; and read in the same statements for many sessions as for
 * one. Tools are made by the test and looked for by name, since other tests leave sessions of their own.
 */
final class ToolHoursReportTest extends ToolSessionsTestCase
{
    /** What runs a report, held everywhere. */
    private const array RUNS_REPORTS = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView];

    /** How many more sessions the counting test opens. */
    private const int MORE_SESSIONS = 4;

    #[\Override]
    protected function setUp(): void
    {
        // The clock stands at noon UTC of the day the test starts, before anything is made, so that a test
        // that moves it on to a later hour of the day never moves it back before what it made.
        $this->travelTo(CarbonImmutable::now()->utc()->startOfDay()->setTime(12, 0));
        parent::setUp();
    }

    public function test_each_tool_s_sessions_people_and_time_are_counted_and_kept_to_an_area(): void
    {
        $top = $this->area();
        $inside = $this->area($top);
        $elsewhere = $this->area();
        $lathe = $this->tool(['areaId' => $inside]);
        $saw = $this->tool(['areaId' => $elsewhere, 'sessionSeconds' => 3600]);
        $lathes = $this->readerAt($lathe);
        $saws = $this->readerAt($saw);
        [$one, $two] = [$this->states->inGoodStanding(), $this->states->inGoodStanding()];
        $first = $this->days()->today();
        $this->scan($one, $lathes);
        $this->travel(12)->minutes();
        $this->scan($one, $lathes);
        $this->scan($two, $lathes);
        $this->scan($one, $saws);
        $this->travel(2)->hours();
        $runner = $this->runner();
        $period = ['from' => $first, 'to' => $this->days()->today()];

        $all = $this->byTool($this->runReport(['comparePrevious' => true, ...$period], $runner));
        $kept = $this->byTool($this->runReport(['parameters' => ['areaId' => $top], ...$period], $runner));

        $this->assertSame(['area' => $this->nameOf('areas', $inside), 'sessions' => 2, 'people' => 2, 'hoursUsed' => '2.2', 'minutesUsed' => 132], $all[$this->nameOf('tools', $lathe)] ?? null, 'Twelve minutes scanned off, and two hours open so far.');
        $this->assertSame(['area' => $this->nameOf('areas', $elsewhere), 'sessions' => 1, 'people' => 1, 'hoursUsed' => '1.0', 'minutesUsed' => 60], $all[$this->nameOf('tools', $saw)] ?? null, 'A session never ended counts to its limit.');
        $this->assertSame([$this->nameOf('tools', $lathe)], array_keys(array_intersect_key($kept, $all)), 'Kept to an area, a tool of an area inside it counts and one elsewhere does not.');
    }

    public function test_a_session_that_ended_after_the_period_counts_whole_in_the_period_it_started_in(): void
    {
        $lathe = $this->tool();
        $reader = $this->readerAt($lathe);
        $person = $this->states->inGoodStanding();
        // Tomorrow's half past eleven at night, never today's: late in the day today's has passed, and a clock
        // set back to before the tool and the person were made counts no session.
        $this->travelTo(CarbonImmutable::instance($this->days()->startOf($this->days()->today()))->addDay()->setTime(23, 30));
        $day = $this->days()->today();
        $this->scan($person, $reader);
        $this->travel(90)->minutes();
        $this->scan($person, $reader);

        $rows = $this->byTool($this->runReport(['from' => $day, 'to' => $day], $this->runner()));

        $this->assertSame([1, '1.5', 90], [$rows[$this->nameOf('tools', $lathe)]['sessions'] ?? null, $rows[$this->nameOf('tools', $lathe)]['hoursUsed'] ?? null, $rows[$this->nameOf('tools', $lathe)]['minutesUsed'] ?? null], 'The hour after the period\'s last day is counted with it.');
    }

    public function test_a_steward_of_some_areas_is_refused(): void
    {
        $steward = $this->steward($this->area());
        $this->grantPermissions($steward['person'], self::RUNS_REPORTS);

        $this->callOperation('POST', '/api/v1/reports/toolHours/runs', ['from' => $this->days()->today(), 'to' => $this->days()->today()], $steward['headers'])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.toolSession.view');
    }

    public function test_it_costs_the_same_statements_for_many_sessions_as_for_one(): void
    {
        $reader = $this->readerAt($this->tool());
        $this->scan($this->states->inGoodStanding(), $reader);
        $definition = $this->app->make(ReportDefinitions::class)->find('toolHours');
        $this->assertNotNull($definition);
        $query = static fn (MembershipDays $days): ReportQuery => new ReportQuery($days->today(), $days->today(), $days->now());
        $one = $this->statementsOf(fn (): array => $definition->rows($query($this->days()), 10_000));
        foreach (range(1, self::MORE_SESSIONS) as $more) {
            $this->scan($this->states->inGoodStanding(), $this->readerAt($this->tool()));
        }

        $this->assertSame($one, $this->statementsOf(fn (): array => $definition->rows($query($this->days()), 10_000)), 'More sessions at more tools take no read of their own.');
    }

    /**
     * Run Tool hours through its operation as a caller, answered as declared and done in the call.
     *
     * @param  array<string, mixed>  $body  The period, and anything else asked.
     * @param  array<string, string>  $as  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(array $body, array $as): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/toolHours/runs', $body, $as)->assertStatus(202);
        $this->app->forgetInstance(RunReportRequest::class);
        $this->assertRespondsAsDeclared($response);
        $this->assertSame('done', $response->json('state'));

        return $response;
    }

    /**
     * A run's rows, each its cells but the tool's name, by the tool's name.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return array<string, array<string, mixed>>
     */
    private function byTool(TestResponse $response): array
    {
        $rows = [];
        foreach ((array) $response->json('result.rows') as $row) {
            $cells = array_column((array) $row['cells'], 'value', 'column');
            $rows[(string) $cells['tool']] = array_diff_key($cells, ['tool' => true]);
        }

        return $rows;
    }

    /**
     * A person who reads the access record and views areas everywhere, and runs reports.
     *
     * @return array<string, string> Their headers.
     */
    private function runner(): array
    {
        return $this->admin([...self::viewing([Area::Access]), ...self::RUNS_REPORTS])['headers'];
    }

    /**
     * Make an area through the operation.
     *
     * @param  ?string  $parentId  The area it goes inside; null for the top.
     * @return string Its id.
     */
    private function area(?string $parentId = null): string
    {
        $id = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => $parentId], $this->manager['headers'])->assertStatus(201)->json('id');
        $this->app->forgetInstance(CreateAreaRequest::class);

        return $id;
    }

    /**
     * The name of a tool or an area, by its public id.
     *
     * @param  string  $table  `tools` or `areas`.
     * @param  string  $id  Its public id.
     */
    private function nameOf(string $table, string $id): string
    {
        return (string) DB::table($table)->where('public_id', $id)->value('name');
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

    /**
     * The permissions to view every record of the areas named, what a holder who only looks there holds.
     *
     * @param  list<Area>  $areas  The areas.
     * @return list<Permission> Their view permissions.
     */
    private static function viewing(array $areas): array
    {
        return array_values(array_filter(self::everyPermissionOf($areas), static fn (Permission $permission): bool => $permission->action() === 'view'));
    }
}
