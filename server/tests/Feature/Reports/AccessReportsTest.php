<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\Catalogue\Area as CatalogueArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Reports\ReportDefinitions;
use App\Services\Tools\Tools;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;

/**
 * The three reports of the access record and the tools (docs/design.md REP-4, REP-9, ACC-3, ACC-12,
 * ACC-13), each worked out at the run: the entries by day of the week and hour, with the people who made
 * them, kept to an area where asked; the refused checks by the reader's words for their reason, the most
 * first, a scan that ended a session not among them; and each tool's hours out of service in a period, its area's marks and those above it counted,
 * overlapping marks once, read from the audit trail. A steward who holds the access permissions for one
 * area alone is refused all three, and the time out of service costs the same statements for ten tools as
 * for one.
 *
 * The clock is stopped on a Wednesday of this test's own, far from where other tests write, so a period's
 * counts are this test's alone; places are made by the test and looked for by name.
 */
final class AccessReportsTest extends ReportsTestCase
{
    /** How many tools the counting test adds. */
    private const int MORE_TOOLS = 9;

    private MembershipDays $days;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->days = $this->app->make(MembershipDays::class);
        $far = CarbonImmutable::now()->addYears(4)->addDays(random_int(1, 3000));
        $this->travelTo(CarbonImmutable::instance($this->days->startOf($this->days->dayOf($far)))->next(CarbonImmutable::WEDNESDAY)->setTime(12, 0));
    }

    public function test_entries_are_counted_by_day_and_hour_with_their_people_and_kept_to_an_area(): void
    {
        $top = $this->area('Top');
        $inside = $this->area('Inside', $top);
        $tool = $this->tool('Lathe', $inside);
        $elsewhere = $this->area('Elsewhere');
        [$one, $two] = [$this->people->person(), $this->people->person()];
        $this->check($one, ['area_id' => $top->id], $this->moment(-2, 10, 15));
        $this->check($two, ['area_id' => $top->id], $this->moment(-2, 10, 40));
        $this->check($one, ['area_id' => $elsewhere->id], $this->moment(-2, 10, 50));
        $this->check($one, ['tool_id' => $tool->id], $this->moment(-2, 14, 30));
        $this->check($two, ['area_id' => $inside->id], $this->moment(0, 10, 5));
        $this->check($two, ['area_id' => $top->id], $this->moment(-2, 10, 20), AccessReason::MembershipLapsed);
        $this->check($one, ['area_id' => $top->id], $this->moment(-4, 9, 0));
        $this->check($two, ['area_id' => $top->id], $this->moment(-2, 14, 45), action: AccessAction::Ask);
        $admin = $this->recordReader();

        $all = $this->runReport('accessEntriesByHour', ['from' => $this->day(-2), 'to' => $this->day(0), 'comparePrevious' => true], $admin);
        $kept = $this->runReport('accessEntriesByHour', ['from' => $this->day(-2), 'to' => $this->day(0), 'parameters' => ['areaId' => $top->public_id]], $admin);

        $this->assertSame([
            ['day' => 'Monday', 'hour' => 10, 'entries' => 3, 'people' => 2],
            ['day' => 'Monday', 'hour' => 14, 'entries' => 1, 'people' => 1],
            ['day' => 'Wednesday', 'hour' => 10, 'entries' => 1, 'people' => 1],
        ], $this->rows($all), 'A refused check is no entry, nor is an ask; Monday comes first.');
        $this->assertSame([['column' => 'entries', 'value' => 5, 'currency' => null]], self::withoutTags($all->json('result.totals')), 'Entries are totaled, people are not.');
        $this->assertSame([['column' => 'entries', 'value' => 1, 'currency' => null]], self::withoutTags($all->json('result.previousTotals')), 'The period before is set beside it.');
        $this->assertSame([
            ['day' => 'Monday', 'hour' => 10, 'entries' => 2, 'people' => 2],
            ['day' => 'Monday', 'hour' => 14, 'entries' => 1, 'people' => 1],
            ['day' => 'Wednesday', 'hour' => 10, 'entries' => 1, 'people' => 1],
        ], $this->rows($kept), 'Kept to an area: an area inside it and a tool there count, another area does not.');
    }

    public function test_refusals_are_counted_by_the_reader_s_words_for_their_reason_the_most_first(): void
    {
        $place = $this->area('Door');
        $person = $this->people->person();
        foreach ([1, 2, 3] as $minute) {
            $this->check($person, ['area_id' => $place->id], $this->moment(-1, 9, $minute), AccessReason::MembershipLapsed);
        }
        $this->check($person, ['area_id' => $place->id], $this->moment(-1, 9, 5), AccessReason::AgreementMissing);
        $this->check(null, [], $this->moment(-1, 9, 6), AccessReason::CredentialUnknown);
        $this->check($person, ['area_id' => $place->id], $this->moment(-1, 9, 7));
        $this->check($person, ['area_id' => $place->id], $this->moment(-1, 9, 8), AccessReason::SessionEnded);
        $this->check($person, ['area_id' => $place->id], $this->moment(-1, 9, 9), AccessReason::MembershipLapsed, AccessAction::Ask);
        $admin = $this->recordReader();

        $all = $this->runReport('accessRefusals', ['from' => $this->day(-1), 'to' => $this->day(0)], $admin);
        $kept = $this->runReport('accessRefusals', ['from' => $this->day(-1), 'to' => $this->day(0), 'parameters' => ['areaId' => $place->public_id]], $admin);

        $this->assertSame([
            ['reason' => 'Dues not paid', 'refusals' => 3],
            ['reason' => 'Not signed yet', 'refusals' => 1],
            ['reason' => 'Code not known', 'refusals' => 1],
        ], $this->rows($all), 'An allowed check, a scan that ended a session and an ask are not counted; a check at no place is.');
        $this->assertSame([['column' => 'refusals', 'value' => 5, 'currency' => null]], self::withoutTags($all->json('result.totals')));
        $this->assertSame(['Dues not paid', 'Not signed yet'], array_column($this->rows($kept), 'reason'), 'Kept to an area, a check at no place is left out.');
    }

    public function test_each_tool_s_time_out_of_service_counts_its_own_marks_and_those_of_the_areas_above_it_once(): void
    {
        $now = CarbonImmutable::now();
        $made = $this->moment(-10, 8, 0);
        $steps = [];
        foreach ([['standing', true, -10, 9], ['lifted', true, -2, 10], ['lifted', false, -2, 13], ['top', true, -1, 9], ['under', true, -1, 10], ['top', false, -1, 11], ['under', false, -1, 12]] as [$what, $marks, $days, $hour]) {
            $steps[] = [$what, $marks, $this->moment($days, $hour, 0)];
        }
        $this->travelTo($made);
        $top = $this->area('Shop');
        $room = $this->area('Room', $top);
        $lifted = $this->tool('Saw', $top);
        $standing = $this->tool('Drill', $top);
        $under = $this->tool('Router', $room);
        $places = ['standing' => $standing, 'lifted' => $lifted, 'top' => $top, 'under' => $under];
        foreach ($steps as [$what, $marks, $when]) {
            $this->travelTo($when);
            $marks ? $this->mark($places[$what]) : $this->lift($places[$what]);
        }
        $this->travelTo($now);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessToolView]);

        $rows = [];
        foreach ($this->rows($this->runReport('toolTimeOutOfService', ['from' => $this->day(-3), 'to' => $this->day(0)], $admin)) as $row) {
            $rows[$row['tool']] = $row;
        }

        $sinceStart = number_format((CarbonImmutable::now()->getTimestamp() - $this->days->startOf($this->day(-3))->getTimestamp()) / 3600, 1, '.', '');
        $this->assertSame(['tool' => $lifted->name, 'area' => $top->name, 'hoursOutOfService' => '5.0', 'marksBegun' => 2], $rows[$lifted->name] ?? null, 'Its own three hours and two of its area\'s, which began in the period.');
        $this->assertSame(['tool' => $standing->name, 'area' => $top->name, 'hoursOutOfService' => $sinceStart, 'marksBegun' => 1], $rows[$standing->name] ?? null, 'A mark from before the period counts from its start to now, and is not begun in it.');
        $this->assertSame(['tool' => $under->name, 'area' => $room->name, 'hoursOutOfService' => '3.0', 'marksBegun' => 2], $rows[$under->name] ?? null, 'The mark above its area and its own overlap, and count once.');
    }

    public function test_the_time_out_of_service_costs_the_same_statements_for_ten_tools_as_for_one(): void
    {
        $area = $this->area('Bench');
        $this->mark($this->tool('First', $area));
        $definition = $this->app->make(ReportDefinitions::class)->find('toolTimeOutOfService');
        $this->assertNotNull($definition);
        $query = new ReportQuery($this->day(-1), $this->day(0), $this->days->momentOf($this->day(0)));
        $one = $this->statementsOf(static fn (): array => $definition->rows($query, 10_000));
        foreach (range(1, self::MORE_TOOLS) as $n) {
            $this->mark($this->tool('More '.$n, $area));
        }

        $this->assertSame($one, $this->statementsOf(static fn (): array => $definition->rows($query, 10_000)), 'Nine more marked tools take no read of their own.');
    }

    public function test_a_steward_of_one_area_is_refused_each_of_the_three(): void
    {
        $steward = $this->steward($this->area('Steward\'s')->public_id);
        $period = ['from' => $this->day(-1), 'to' => $this->day(0)];

        foreach (['accessEntriesByHour' => 'access.record.view', 'accessRefusals' => 'access.record.view', 'toolTimeOutOfService' => 'access.tool.view'] as $report => $permission) {
            $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $period, $steward)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $permission);
        }
    }

    /**
     * A moment some days from today at an hour of the organization's day.
     *
     * @param  int  $days  How many days on; a negative count goes back.
     * @param  int  $hour  The hour.
     * @param  int  $minute  The minute.
     */
    private function moment(int $days, int $hour, int $minute): CarbonImmutable
    {
        return CarbonImmutable::instance($this->days->startOf($this->day($days)))->setTime($hour, $minute);
    }

    /**
     * A day some days from today, `Y-m-d`.
     *
     * @param  int  $days  How many days on; a negative count goes back.
     */
    private function day(int $days): string
    {
        return $this->days->dayOf(CarbonImmutable::now()->addDays($days));
    }

    /**
     * An area of the test's own.
     *
     * @param  string  $name  The start of its name.
     * @param  ?Area  $parent  The area it is inside; null for the top.
     */
    private function area(string $name, ?Area $parent = null): Area
    {
        $area = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(Areas::class)->create($name.' '.$this->ids->next()->value, $parent, null));
        $this->assertInstanceOf(Area::class, $area);

        return $area;
    }

    /**
     * A tool of the test's own.
     *
     * @param  string  $name  The start of its name.
     * @param  Area  $area  Its area.
     */
    private function tool(string $name, Area $area): Tool
    {
        $tool = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(Tools::class)->create($name.' '.$this->ids->next()->value, $area));
        $this->assertInstanceOf(Tool::class, $tool);

        return $tool;
    }

    /**
     * Mark a tool or an area out of service now.
     *
     * @param  Tool|Area  $place  The place.
     */
    private function mark(Tool|Area $place): void
    {
        $marked = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $place instanceof Tool
            ? $this->app->make(Tools::class)->takeOutOfService($place, 'Being repaired', ActedBy::system())
            : $this->app->make(Areas::class)->takeOutOfService($place, 'Being repaired', ActedBy::system()));
        $this->assertNotNull($marked instanceof Tool || $marked instanceof Area ? $marked->out_of_service_since : null);
    }

    /**
     * Lift a tool's or an area's mark now.
     *
     * @param  Tool|Area  $place  The place.
     */
    private function lift(Tool|Area $place): void
    {
        $lifted = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $place instanceof Tool
            ? $this->app->make(Tools::class)->returnToService($place)
            : $this->app->make(Areas::class)->returnToService($place));
        $this->assertTrue($lifted instanceof Tool || $lifted instanceof Area);
        $this->assertNull($lifted->out_of_service_since);
    }

    /**
     * Write one check to the access record, as the one decider writes it.
     *
     * @param  ?Person  $person  Whose credential it was; null for one nobody holds.
     * @param  array{tool_id?: int, area_id?: int}  $place  Where the reader was; empty for nowhere.
     * @param  CarbonImmutable  $at  When.
     * @param  ?AccessReason  $refused  Why it was refused; null for a check that allowed.
     * @param  AccessAction  $action  What the caller was doing.
     */
    private function check(?Person $person, array $place, CarbonImmutable $at, ?AccessReason $refused = null, AccessAction $action = AccessAction::Start): void
    {
        $this->actors->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static fn (): bool => (new AccessRecord([
            'action' => $action,
            'person_id' => $person?->id,
            'credential_type' => $person === null ? null : AccessCredentialType::Badge,
            'allowed' => $refused === null,
            'reason' => $refused,
            'checked_at' => $at->utc(),
            'tool_id' => $place['tool_id'] ?? null,
            'area_id' => $place['area_id'] ?? null,
            'agreements_not_asked' => false,
        ]))->save()));
    }

    /**
     * An admin who reads the access record and views areas everywhere, and runs reports.
     *
     * @return array<string, string> Their headers.
     */
    private function recordReader(): array
    {
        [, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessAccessRecordView, Permission::AccessToolSessionView, Permission::AccessAreaView]);

        return $headers;
    }

    /**
     * A person who views access within one area alone, and runs reports everywhere.
     *
     * @param  string  $areaId  The area.
     * @return array<string, string> Their headers.
     */
    private function steward(string $areaId): array
    {
        [$person, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        $levels = [];
        foreach (CatalogueArea::cases() as $area) {
            $levels[$area->value] = $area === CatalogueArea::Access ? Level::View : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Steward '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $areaId)));

        return $headers;
    }

    /**
     * Run a report through its operation, answered as declared.
     *
     * @param  string  $report  Its key.
     * @param  array<string, mixed>  $body  The period, and anything else asked.
     * @param  array<string, string>  $as  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(string $report, array $body, array $as): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $body, $as)->assertStatus(202);
        $this->assertAnswersAsDeclared($response);
        $this->assertSame('done', $response->json('state'));

        return $response;
    }

    /**
     * A run's rows, each its cells by column.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return list<array<string, mixed>>
     */
    private function rows(TestResponse $response): array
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
}
