<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\Places\OutOfServiceMarkRequest;
use App\Http\Requests\Tools\CreateToolRequest;
use App\Http\Requests\Tools\ListToolsRequest;
use App\Models\Areas\Area as AreaRecord;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Services\Tools\Tools;
use App\Support\Permissions\HoldingLimit;
use App\Support\Reports\ReportQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;

/**
 * The list of tools as a report (docs/design.md REP-3, ADM-1, ACC-29): it gives the tools the list gives
 * under the same filters, by the same names, in the list's order, each in service or not as the list
 * works it out up the tree; a run for a past day holds the tools on file by its end; a filter the list
 * refuses finds none; and a run costs the same statements for one tool as for fifty-one. The tools are
 * access data, so the report is refused to a caller without the permission that views them and to a
 * steward who holds it for some areas alone, whether run, saved as a view or scheduled, and a key that
 * holds it is answered.
 *
 * Tools are made in areas of the test's own and looked for by those areas, since other tests of the run
 * leave tools of their own.
 */
final class ToolListReportTest extends ReportsTestCase
{
    /** The form requests of the list and of making places, forgotten after each call. */
    private const array PLACE_REQUESTS = [ListToolsRequest::class, CreateToolRequest::class, CreateAreaRequest::class, OutOfServiceMarkRequest::class];

    /** How many tools the test of a run's cost adds. */
    private const int MORE_TOOLS = 50;

    public function test_the_report_gives_the_tools_the_list_gives_under_the_same_filters(): void
    {
        $manager = $this->manager();
        $top = $this->area($manager);
        $inside = $this->area($manager, $top);
        $working = $this->tool($manager, 'A working '.$this->ids->next()->value, $top);
        $own = $this->tool($manager, 'B marked '.$this->ids->next()->value, $top);
        $inherited = $this->tool($manager, 'C inside '.$this->ids->next()->value, $inside);
        $retired = $this->tool($manager, 'D retired '.$this->ids->next()->value, $top);
        $this->callOperationFromRead('POST', '/api/v1/tools/'.$own['id'].'/takeOutOfService', ['reason' => 'Blade being replaced'], $manager)->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/areas/'.$inside.'/takeOutOfService', ['reason' => 'Room being painted'], $manager)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/tools/'.$retired['id'], null, $manager)->assertStatus(200);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessToolView]);

        foreach ([['areaId' => $top], ['areaId' => $top, 'inService' => 'false'], ['areaId' => $top, 'inService' => 'true'], ['areaId' => $inside], ['areaId' => $top, 'retired' => 'true']] as $filters) {
            $listed = (array) $this->callOperation('GET', '/api/v1/tools?'.http_build_query([...$filters, 'limit' => 200]), null, $admin)->assertStatus(200)->json('items');
            $rows = $this->rows($this->runReport($filters, $admin));
            $this->assertSame(array_column($listed, 'name'), array_column($rows, 'name'), 'The report keeps to the list under '.json_encode($filters));
            $this->assertSame(array_column($listed, 'inService'), array_column($rows, 'inService'));
            $this->assertSame(array_column($listed, 'outOfServiceReason'), array_column($rows, 'outOfServiceReason'));
        }

        $rows = $this->rows($this->runReport(['areaId' => $top], $admin));
        $this->assertSame([$working['name'], $own['name'], $inherited['name']], array_column($rows, 'name'), 'By name, an area inside included, the retired left out.');
        $this->assertSame([true, null, null, null], [$rows[0]['inService'], $rows[0]['outOfServiceSince'], $rows[0]['outOfServiceReason'], $rows[0]['retiredAt']]);
        $this->assertSame([false, 'Blade being replaced'], [$rows[1]['inService'], $rows[1]['outOfServiceReason']]);
        $this->assertNotNull($rows[1]['outOfServiceSince']);
        $this->assertSame([false, 'Room being painted'], [$rows[2]['inService'], $rows[2]['outOfServiceReason']], 'A mark of its area is the tool\'s.');
        $gone = $this->rows($this->runReport(['areaId' => $top, 'retired' => 'true'], $admin));
        $this->assertSame([$retired['name']], array_column($gone, 'name'), 'The retired alone where asked.');
        $this->assertNotNull($gone[0]['retiredAt']);
        $topName = $this->stored(AreaRecord::class)->where('public_id', $top)->value('name');
        $this->assertSame([$topName, $topName], [$rows[0]['area'], $gone[0]['area']]);
    }

    public function test_a_run_for_a_past_day_holds_the_tools_on_file_by_its_end(): void
    {
        $manager = $this->manager();
        $area = $this->area($manager);
        $early = $this->tool($manager, 'Early '.$this->ids->next()->value, $area);
        $this->travel(2)->days();
        $this->tool($this->manager(), 'Late '.$this->ids->next()->value, $area);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessToolView]);
        $yesterday = now()->subDay()->format('Y-m-d');

        $past = $this->callOperation('POST', '/api/v1/reports/toolList/runs', ['on' => $yesterday, 'parameters' => ['areaId' => $area]], $admin)->assertStatus(202);
        $this->assertSame([$early['name']], array_column($this->rows($past), 'name'));
        $this->assertCount(2, $this->rows($this->runReport(['areaId' => $area], $admin)), 'Today holds both.');
    }

    public function test_a_filter_the_list_would_refuse_finds_nothing(): void
    {
        $manager = $this->manager();
        $this->tool($manager, 'Any '.$this->ids->next()->value);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessToolView]);

        $this->callOperation('GET', '/api/v1/tools?areaId=not-an-id', null, $admin)->assertStatus(400);
        $this->assertSame([], $this->rows($this->runReport(['areaId' => 'not-an-id'], $admin)));
        $this->assertSame([], $this->rows($this->runReport(['areaId' => $this->unknownId()->value], $admin)), 'An area not on file keeps every tool out, as the list does.');
    }

    public function test_a_run_costs_the_same_statements_for_one_tool_as_for_fifty_one(): void
    {
        $manager = $this->manager();
        $areaId = $this->area($manager);
        $area = $this->stored(AreaRecord::class)->where('public_id', $areaId)->firstOrFail();
        $tools = $this->app->make(Tools::class);
        $definition = $this->app->make(ReportDefinitions::class)->find('toolList');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $tools->create('Tool '.$this->ids->next()->value, $area));
        $query = static fn (): ReportQuery => new ReportQuery($days->today(), $days->today(), $days->now(), ['areaId' => $areaId]);
        $before = $this->queriesOf(static fn (): array => $definition->rows($query(), 10_000));
        $this->actors->actingAs(FakeActorContext::person(), function () use ($tools, $area): void {
            foreach (range(1, self::MORE_TOOLS) as $ignored) {
                $tools->create('Tool '.$this->ids->next()->value, $area);
            }
        });
        $rows = [];
        $after = $this->queriesOf(static function () use ($definition, $query, &$rows): array {
            return $rows = $definition->rows($query(), 10_000);
        });

        $this->assertCount(self::MORE_TOOLS + 1, $rows);
        $this->assertSame($before, $after, 'Fifty more tools take no read of their own.');
        $this->assertCount(4, $definition->rows($query(), 3), 'A run gives its limit and one row past it.');
    }

    public function test_a_steward_of_one_area_is_refused_the_run_a_saved_view_and_a_schedule(): void
    {
        $manager = $this->manager();
        $area = $this->area($manager);
        $this->tool($manager, 'Steward\'s '.$this->ids->next()->value, $area);
        $steward = $this->steward($area);

        $this->callOperation('GET', '/api/v1/tools', null, $steward)->assertStatus(200);
        $this->callOperation('POST', '/api/v1/reports/toolList/runs', [], $steward)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.tool.view');
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'toolList', 'name' => 'Tools'], [...$steward, 'Idempotency-Key' => $this->ids->next()->value])
            ->assertStatus(403)->assertJsonPath('error.permission', 'access.tool.view');
        $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'toolList', 'frequency' => 'daily', 'roleId' => $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView])->public_id], [...$steward, 'Idempotency-Key' => $this->ids->next()->value])
            ->assertStatus(403)->assertJsonPath('error.permission', 'access.tool.view');
    }

    public function test_a_caller_without_the_permission_is_refused_and_a_key_that_holds_it_is_answered(): void
    {
        $manager = $this->manager();
        $area = $this->area($manager);
        $tool = $this->tool($manager, 'Keyed '.$this->ids->next()->value, $area);
        [, $reportsAlone] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);

        $this->callOperation('GET', '/api/v1/tools', null, $reportsAlone)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/reports/toolList/runs', [], $reportsAlone)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.tool.view');
        $key = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessToolView]);
        $this->assertSame([$tool['name']], array_column($this->rows($this->runReport(['areaId' => $area], $key)), 'name'));
    }

    /**
     * Call an operation, as the base class does, forgetting the list's and the places' form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::PLACE_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person signed in who manages tools and areas and marks them out of service, everywhere.
     *
     * @return array<string, string>
     */
    private function manager(): array
    {
        [, $headers] = $this->signedIn([Permission::AccessToolCreate, Permission::AccessToolDelete, Permission::AccessToolEdit, Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit, Permission::AccessAreaReturnToService, Permission::AccessAreaTakeOutOfService, Permission::AccessToolReturnToService, Permission::AccessToolTakeOutOfService]);

        return $headers;
    }

    /**
     * A person signed in who views tools within one area alone, and runs reports and makes views and
     * schedules everywhere.
     *
     * @param  string  $areaId  The area.
     * @return array<string, string>
     */
    private function steward(string $areaId): array
    {
        [$person, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView]);
        $this->grantPermissions($person, self::viewing([Area::Access]), new HoldingLimit(HoldingLimitType::Area, $areaId));

        return $headers;
    }

    /**
     * Make an area through the operation.
     *
     * @param  array<string, string>  $as  The manager's headers.
     * @param  ?string  $parentId  The area it goes inside; null for the top.
     * @return string Its id.
     */
    private function area(array $as, ?string $parentId = null): string
    {
        return (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => $parentId], $as)->assertStatus(201)->json('id');
    }

    /**
     * Make a tool through the operation.
     *
     * @param  array<string, string>  $as  The manager's headers.
     * @param  string  $name  Its name.
     * @param  ?string  $areaId  Its area; null for none.
     * @return array{id: string, name: string}
     */
    private function tool(array $as, string $name, ?string $areaId = null): array
    {
        $id = (string) $this->callOperation('POST', '/api/v1/tools', ['name' => $name, 'areaId' => $areaId], $as)->assertStatus(201)->json('id');

        return ['id' => $id, 'name' => $name];
    }

    /**
     * Run the report for today with some of its filters, answered as declared.
     *
     * @param  array<string, string>  $filters  The list's filters, by name.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(array $filters, array $headers): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/toolList/runs', $filters === [] ? [] : ['parameters' => $filters], $headers)->assertStatus(202);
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
    private function queriesOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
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
