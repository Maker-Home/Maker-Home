<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\PermissionAnswer;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Access\CheckAccessRequest;
use App\Http\Requests\Access\ListAccessRecordsRequest;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\Hardware\AddHardwareRequest;
use App\Http\Requests\Tools\CreateToolRequest;
use App\Jobs\Reports\SendReportSchedules;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area as AreaRecord;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Tools\Tool;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportRunAnswers;
use App\Services\Reports\ReportSchedules;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Badges\BadgeCodes;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\FakeActorContext;
use Tests\Support\Hardware\BuildingNetwork;
use Tests\Support\Hardware\DeviceKeys;
use Tests\Support\Reports\WithheldForEveryRecord;

/**
 * The access record as a report (docs/design.md REP-3, ADM-1, ACC-13, SEC-10): it gives the checks the
 * list gives under each of its filters, by the same names, newest first, a preset of days resolved on the
 * run's day; a run for a past day holds the checks on file by its end; a value the list refuses finds
 * nothing; a filter on a tool, an area or hardware asks what the list asks for it, on a run, a saved view
 * and a schedule; a holder kept to one area is refused all three; a check of a person whose name the
 * caller may not see is in no row, while one of nobody is; a place column is empty to a reader without its
 * permission on a check of nobody as on a person's, and a run grouped by it gives that reader one group
 * with an empty key; an export holds nothing that was scanned; a
 * key holding the permission is answered; and a run costs the same statements for fifty more checks.
 *
 * The clock is stopped at a moment of this test's own, and checks are made in areas of the test's own
 * and looked for by those areas, since other tests of the run leave checks of their own.
 */
final class AccessRecordListReportTest extends ReportsTestCase
{
    /** The form requests of the list, of a check and of making places and hardware, forgotten after each call. */
    private const array PLACE_REQUESTS = [ListAccessRecordsRequest::class, CheckAccessRequest::class, CreateAreaRequest::class, CreateToolRequest::class, AddHardwareRequest::class];

    /** What reading the access record with people's names asks. */
    private const array READS = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::AccessAccessRecordView, Permission::AccessToolSessionView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    /** How many checks the test of a run's cost adds. */
    private const int MORE_CHECKS = 50;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now()->addYears(3)->addDays(random_int(1, 3000))->setTime(12, 0));
    }

    public function test_the_report_gives_the_checks_the_list_gives_under_each_filter(): void
    {
        $manager = $this->manager();
        $top = $this->area($manager);
        $inside = $this->area($manager, $top['id']);
        $tool = $this->tool($manager, $inside['id']);
        $reader = $this->reader($manager);
        $person = $this->people->person();
        $other = $this->people->person();
        $this->entry($person, ['tool_id' => $tool['key'], 'area_id' => null], CarbonImmutable::now()->subMinutes(30), true, null, AccessCredentialType::AccessCard, $reader['keyRow']);
        $this->entry($other, ['tool_id' => null, 'area_id' => $top['key']], CarbonImmutable::now()->subMinutes(20), true, null, AccessCredentialType::Badge);
        $this->entry(null, ['tool_id' => null, 'area_id' => $top['key']], CarbonImmutable::now()->subMinutes(10), false, AccessReason::CredentialUnknown, null, $reader['keyRow']);
        $this->entry($person, ['tool_id' => null, 'area_id' => $inside['key']], CarbonImmutable::now()->subDays(3), false, AccessReason::Suspended, AccessCredentialType::Badge);
        [, $admin] = $this->signedIn(self::READS);
        $middle = CarbonImmutable::now()->subMinutes(25)->utc()->format('Y-m-d\TH:i:s\Z');

        $filters = [
            ['areaId' => $top['id']],
            ['areaId' => $inside['id']],
            ['areaId' => $top['id'], 'personId' => $person->public_id],
            ['toolId' => $tool['id']],
            ['hardwareId' => $reader['id']],
            ['areaId' => $top['id'], 'allowed' => 'true'],
            ['areaId' => $top['id'], 'allowed' => 'false'],
            ['areaId' => $top['id'], 'reason' => 'credentialUnknown'],
            ['areaId' => $top['id'], 'reason' => 'suspended'],
            ['areaId' => $top['id'], 'checkedAtFrom' => $middle],
            ['areaId' => $top['id'], 'checkedAtBefore' => $middle],
            ['areaId' => $top['id'], 'checkedAtPreset' => 'today'],
            ['areaId' => $top['id'], 'checkedAtPreset' => 'last7Days'],
        ];
        foreach ($filters as $filter) {
            $listed = (array) $this->callOperation('GET', '/api/v1/accessRecords?'.http_build_query([...$filter, 'limit' => 100]), null, $admin)->assertStatus(200)->json('items');
            $this->assertSame(array_map(self::listed(...), array_values(array_filter($listed, is_array(...)))), array_map(self::reported(...), $this->rows($this->runReport($filter, $admin))), 'The report keeps to the list under '.json_encode($filter));
        }

        $rows = $this->rows($this->runReport(['areaId' => $top['id']], $admin));
        $this->assertSame([null, $other->display_name, $person->display_name, $person->display_name], array_column($rows, 'person'), 'Newest first, a check of nobody naming nobody.');
        $this->assertSame([false, true, true, false], array_column($rows, 'allowed'));
        $this->assertSame(['credentialUnknown', null, null, 'suspended'], array_column($rows, 'reason'));
        $this->assertSame([null, 'badge', 'accessCard', 'badge'], array_column($rows, 'credentialType'));
        $this->assertCount(3, $this->rows($this->runReport(['areaId' => $top['id'], 'checkedAtPreset' => 'today'], $admin)), 'A preset is resolved on the run\'s day.');
    }

    public function test_the_report_leaves_the_asks_out_unless_its_filter_asks_for_them_as_the_list_gives_them(): void
    {
        $manager = $this->manager();
        $room = $this->area($manager);
        $person = $this->people->person();
        $this->entry($person, ['tool_id' => null, 'area_id' => $room['key']], CarbonImmutable::now()->subMinutes(20));
        $this->entry($person, ['tool_id' => null, 'area_id' => $room['key']], CarbonImmutable::now()->subMinutes(10), action: AccessAction::Ask);
        [, $admin] = $this->signedIn(self::READS);

        $this->assertCount(1, $this->rows($this->runReport(['areaId' => $room['id']], $admin)), 'The asks are left out.');
        foreach (['start', 'ask'] as $action) {
            $filter = ['areaId' => $room['id'], 'action' => $action];
            $listed = (array) $this->callOperation('GET', '/api/v1/accessRecords?'.http_build_query([...$filter, 'limit' => 100]), null, $admin)->assertStatus(200)->json('items');
            $this->assertCount(1, $listed);
            $this->assertSame(array_map(self::listed(...), array_values(array_filter($listed, is_array(...)))), array_map(self::reported(...), $this->rows($this->runReport($filter, $admin))), 'The report keeps to the list under '.json_encode($filter));
        }
        $this->assertCount(2, (array) $this->callOperation('GET', '/api/v1/accessRecords?areaId='.$room['id'], null, $admin)->assertStatus(200)->json('items'), 'The list without the filter gives both.');
    }

    public function test_a_run_for_a_past_day_holds_only_the_checks_made_by_its_end(): void
    {
        $manager = $this->manager();
        $area = $this->area($manager);
        $person = $this->people->person();
        $this->entry($person, ['tool_id' => null, 'area_id' => $area['key']], CarbonImmutable::now());
        $this->travel(2)->days();
        $this->entry($person, ['tool_id' => null, 'area_id' => $area['key']], CarbonImmutable::now());
        [, $admin] = $this->signedIn(self::READS);

        $past = $this->callOperation('POST', '/api/v1/reports/accessRecordList/runs', ['on' => now()->subDay()->format('Y-m-d'), 'parameters' => ['areaId' => $area['id']]], $admin)->assertStatus(202);
        $this->assertCount(1, $this->rows($past));
        $this->assertCount(2, $this->rows($this->runReport(['areaId' => $area['id']], $admin)), 'Today holds both.');
    }

    public function test_a_value_the_list_refuses_finds_nothing(): void
    {
        $manager = $this->manager();
        $area = $this->area($manager);
        $this->entry($this->people->person(), ['tool_id' => null, 'area_id' => $area['key']], CarbonImmutable::now());
        [, $admin] = $this->signedIn(self::READS);

        foreach (['personId' => 'not-an-id', 'checkedAtFrom' => 'yesterday', 'checkedAtBefore' => 'soon'] as $field => $value) {
            $this->callOperation('GET', '/api/v1/accessRecords?'.http_build_query(['areaId' => $area['id'], $field => $value]), null, $admin)->assertStatus(400);
            $this->assertSame([], $this->rows($this->runReport(['areaId' => $area['id'], $field => $value], $admin)), $field);
        }
        $this->assertSame([], $this->rows($this->runReport(['areaId' => $this->unknownId()->value], $admin)), 'An area not on file keeps every check out, as the list does.');
        $this->assertSame([], $this->rows($this->runReport(['areaId' => $area['id'], 'personId' => $this->unknownId()->value], $admin)));
    }

    public function test_a_filter_on_a_tool_an_area_or_hardware_is_refused_without_its_permission_on_a_run_and_on_a_schedule_of_a_view_that_keeps_it(): void
    {
        $manager = $this->manager();
        $area = $this->area($manager);
        $tool = $this->tool($manager, $area['id']);
        $reader = $this->reader($manager);
        [, $admin] = $this->signedIn([...self::READS, Permission::ReportsSavedViewOwn, Permission::ReportsReportRunExportPersonalData]);
        $filters = ['toolId' => [$tool['id'], 'access.tool.view'], 'areaId' => [$area['id'], 'access.area.view'], 'hardwareId' => [$reader['id'], 'access.hardware.view', 'access.hardwareRelease.view']];
        $views = [];
        foreach ($filters as $field => [$id, $permission]) {
            $views[] = [$field, $id, $permission, (string) $this->saveView($admin, [$field => $id])->assertStatus(201)->json('id')];
        }
        // The levels give the three with the record's own, so a caller who holds the record's alone for everyone is made here.
        $this->app->instance(PermissionAnswer::class, new WithheldForEveryRecord($this->app->make(PermissionAnswer::class), [Permission::AccessToolView, Permission::AccessAreaView, Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]));
        $this->app->forgetInstance(ReportEngine::class);
        $this->app->forgetInstance(ReportSchedules::class);

        $this->callOperation('POST', '/api/v1/reports/accessRecordList/runs', [], $admin)->assertStatus(202);
        foreach ($views as [$field, $id, $permission, $viewId]) {
            $this->callOperation('POST', '/api/v1/reports/accessRecordList/runs', ['parameters' => [$field => $id]], $admin)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $permission);
            $this->schedule($admin, $viewId)->assertStatus(403)->assertJsonPath('error.permission', $permission);
        }
        $key = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessAccessRecordView, Permission::AccessToolSessionView, Permission::ReportsReportRunExportPersonalData]);
        $this->callOperation('POST', '/api/v1/reports/accessRecordList/runs', ['parameters' => ['toolId' => $tool['id']]], $key)
            ->assertStatus(403)->assertJsonPath('error.permission', 'access.tool.view');
    }

    public function test_a_holder_kept_to_one_area_is_refused_the_run_a_view_and_a_schedule(): void
    {
        $manager = $this->manager();
        $area = $this->area($manager);
        $this->entry(null, ['tool_id' => null, 'area_id' => $area['key']], CarbonImmutable::now(), false, AccessReason::CredentialUnknown);
        $steward = $this->steward($area['id']);
        [, $admin] = $this->signedIn([...self::READS, Permission::ReportsSavedViewOwn]);
        $viewId = (string) $this->saveView($admin, [], true)->assertStatus(201)->json('id');

        $this->callOperation('GET', '/api/v1/accessRecords', null, $steward)->assertStatus(200);
        $this->callOperation('POST', '/api/v1/reports/accessRecordList/runs', [], $steward)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.record.view');
        $this->saveView($steward, [])->assertStatus(403)->assertJsonPath('error.permission', 'access.record.view');
        $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'accessRecordList', 'frequency' => 'daily', 'roleId' => $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView])->public_id], [...$steward, 'Idempotency-Key' => $this->ids->next()->value])
            ->assertStatus(403)->assertJsonPath('error.permission', 'access.record.view');
        $this->assertNotContains($viewId, array_column((array) $this->callOperation('GET', '/api/v1/savedViews?reportKey=accessRecordList', null, $steward)->json('items'), 'id'), 'A view another shares is not given to them.');
    }

    public function test_a_caller_who_may_not_see_a_persons_name_is_given_no_row_of_theirs_and_a_check_of_nobody_is_given(): void
    {
        $manager = $this->manager();
        $area = $this->area($manager);
        $person = $this->people->person();
        $this->entry($person, ['tool_id' => null, 'area_id' => $area['key']], CarbonImmutable::now()->subMinute());
        $this->entry(null, ['tool_id' => null, 'area_id' => $area['key']], CarbonImmutable::now(), false, AccessReason::CredentialUnknown);
        [, $nameless] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessAccessRecordView, Permission::AccessToolSessionView]);
        [, $admin] = $this->signedIn(self::READS);

        $run = $this->runReport(['areaId' => $area['id']], $nameless);
        $this->assertSame([[null, false, 'credentialUnknown']], array_map(static fn (array $row): array => [$row['person'], $row['allowed'], $row['reason']], $this->rows($run)));
        $this->assertStringNotContainsString($person->public_id, (string) $run->getContent());
        $this->assertSame([], $this->rows($this->runReport(['personId' => $person->public_id], $nameless)), 'A look-up of them finds nothing.');
        $this->assertSame([null, $person->display_name], array_column($this->rows($this->runReport(['areaId' => $area['id']], $admin)), 'person'), 'A caller who sees the name is given both.');
    }

    public function test_a_run_holds_nothing_that_was_scanned(): void
    {
        $this->storage();
        // A hardware's key works only from the building's network; this test case's calls come from this range.
        BuildingNetwork::allowLoopback('2001:db8:17::/48');
        $reader = $this->reader($this->manager());
        $person = $this->people->person();
        $code = $this->app->make(BadgeCodes::class)->codeOf($person);
        $unknown = PhoneKey::make()->code($this->ids->next()->value, $this->ids->next()->value, now()->getTimestamp());
        foreach ([$code, $unknown] as $scanned) {
            $this->callOperation('POST', '/api/v1/access/check', ['credential' => $scanned, 'action' => 'start'], ['MH-Integration-Key' => $reader['key']])->assertStatus(200);
        }
        [, $exporter] = $this->signedIn([...self::READS, Permission::ReportsReportRunExportPersonalData]);

        $run = $this->runReport(['hardwareId' => $reader['id']], $exporter);
        $this->assertSame([null, 'badge'], array_column($this->rows($run), 'credentialType'));
        $this->assertStringContainsString($person->display_name, (string) $run->getContent());
        foreach ([$code, $unknown] as $scanned) {
            $this->assertStringNotContainsString($scanned, (string) $run->getContent(), 'What was scanned is in no run.');
        }
    }

    public function test_a_caller_without_the_permission_is_refused_and_a_key_that_holds_it_is_answered(): void
    {
        $manager = $this->manager();
        $area = $this->area($manager);
        $person = $this->people->person();
        $this->entry($person, ['tool_id' => null, 'area_id' => $area['key']], CarbonImmutable::now());
        [, $reportsAlone] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->callOperation('POST', '/api/v1/reports/accessRecordList/runs', [], $reportsAlone)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.record.view');
        $key = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessAccessRecordView, Permission::AccessToolSessionView, Permission::AccessAreaView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);
        $this->assertSame([$person->display_name], array_column($this->rows($this->runReport(['areaId' => $area['id']], $key)), 'person'));
    }

    public function test_each_place_column_is_empty_to_a_key_without_its_permission_in_a_run_as_the_list_leaves_it_out(): void
    {
        $this->storage();
        $manager = $this->manager();
        $area = $this->area($manager);
        $tool = $this->tool($manager, $area['id']);
        $reader = $this->reader($manager);
        $person = $this->people->person();
        $this->entry($person, ['tool_id' => $tool['key'], 'area_id' => null], CarbonImmutable::now()->subMinute(), keyRow: $reader['keyRow']);
        $this->entry($person, ['tool_id' => null, 'area_id' => $area['key']], CarbonImmutable::now(), keyRow: $reader['keyRow']);
        // Two checks of nobody, at moments of this test's own, found among a window's checks by their moment.
        $nobodyAt = CarbonImmutable::now()->subSeconds(30)->setMicrosecond(random_int(1, 499_999));
        $nobodyMoments = [$nobodyAt->utc()->format('Y-m-d H:i:s.u'), $nobodyAt->addMicroseconds(7)->utc()->format('Y-m-d H:i:s.u')];
        $this->entry(null, ['tool_id' => $tool['key'], 'area_id' => null], $nobodyAt, false, AccessReason::CredentialUnknown, null, $reader['keyRow']);
        $this->entry(null, ['tool_id' => null, 'area_id' => $area['key']], $nobodyAt->addMicroseconds(7), false, AccessReason::CredentialUnknown, null, $reader['keyRow']);
        $window = ['checkedAtFrom' => $nobodyAt->subSecond()->utc()->format('Y-m-d\TH:i:s\Z'), 'checkedAtBefore' => $nobodyAt->addSeconds(2)->utc()->format('Y-m-d\TH:i:s\Z')];
        $names = ['tool' => $this->stored(Tool::class)->whereKey($tool['key'])->value('name'), 'area' => $this->stored(AreaRecord::class)->whereKey($area['key'])->value('name'), 'hardware' => $this->stored(Hardware::class)->where('public_id', $reader['id'])->value('name')];
        $columns = ['tool' => Permission::AccessToolView, 'area' => Permission::AccessAreaView, 'hardware' => Permission::AccessHardwareView];
        $base = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessAccessRecordView, Permission::AccessToolSessionView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData];

        foreach ($columns as $column => $permission) {
            $without = $this->key([...$base, ...array_values(array_filter($columns, static fn (Permission $other): bool => $other !== $permission))]);
            $with = $this->key([...$base, ...array_values($columns)]);
            foreach (['without' => $without, 'with' => $with] as $who => $key) {
                $listed = (array) $this->callOperation('GET', '/api/v1/accessRecords?personId='.$person->public_id, null, $key)->assertStatus(200)->json('items');
                $run = $this->runReport(['personId' => $person->public_id], $key);
                $rows = $this->rows($run);
                $this->assertSame(array_map(self::listed(...), array_values(array_filter($listed, is_array(...)))), array_map(self::reported(...), $rows), "{$column} {$who} its permission, as the list answers the same key.");
                $this->assertSame($who === 'with' ? [$names[$column]] : [], array_values(array_unique(array_filter(array_column($rows, $column), static fn (mixed $cell): bool => $cell !== null))), "{$column} {$who} its permission.");
                $nobody = array_values(array_filter($this->rows($this->runReport($window, $key)), static fn (array $row): bool => in_array(CarbonImmutable::parse((string) $row['checkedAt'])->utc()->format('Y-m-d H:i:s.u'), $nobodyMoments, true)));
                $this->assertSame([null, null], array_column($nobody, 'person'), 'Both checks of nobody are given.');
                $this->assertSame($who === 'with' ? [$names[$column]] : [], array_values(array_unique(array_filter(array_column($nobody, $column), static fn (mixed $cell): bool => $cell !== null))), "{$column} {$who} its permission, on a check of nobody.");
            }
        }
    }

    public function test_a_run_grouped_by_a_place_column_the_reader_may_not_see_gives_one_group_with_an_empty_key(): void
    {
        $manager = $this->manager();
        $first = $this->area($manager);
        $second = $this->area($manager);
        $person = $this->people->person();
        $this->entry($person, ['tool_id' => null, 'area_id' => $first['key']], CarbonImmutable::now()->subMinutes(2));
        $this->entry($person, ['tool_id' => null, 'area_id' => $second['key']], CarbonImmutable::now()->subMinute());
        $this->entry($person, ['tool_id' => null, 'area_id' => $second['key']], CarbonImmutable::now());
        $base = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessAccessRecordView, Permission::AccessToolSessionView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData];
        $names = [$this->stored(AreaRecord::class)->whereKey($first['key'])->value('name'), $this->stored(AreaRecord::class)->whereKey($second['key'])->value('name')];

        $grouped = static fn (TestResponse $run): array => array_map(static fn (array $row): array => [array_column((array) $row['cells'], 'value', 'column')['area'], $row['groupCount']], array_values((array) $run->json('result.rows')));
        $without = $this->callOperation('POST', '/api/v1/reports/accessRecordList/runs', ['groupBy' => 'area', 'parameters' => ['personId' => $person->public_id]], $this->key($base))->assertStatus(202);
        $this->assertSame([[null, 3]], $grouped($without), 'One group with an empty key, holding every row.');
        foreach ($names as $name) {
            $this->assertStringNotContainsString((string) $name, (string) $without->getContent());
        }
        $with = $this->callOperation('POST', '/api/v1/reports/accessRecordList/runs', ['groupBy' => 'area', 'parameters' => ['personId' => $person->public_id]], $this->key([...$base, Permission::AccessAreaView]))->assertStatus(202);
        $this->assertSame([[$names[1], 2], [$names[0], 1]], $grouped($with), 'A reader who may see the area is given a group for each, newest first.');
    }

    public function test_a_scheduled_send_gives_each_holder_the_place_columns_their_own_permissions_give(): void
    {
        $manager = $this->manager();
        $area = $this->area($manager);
        $person = $this->people->person();
        $this->entry($person, ['tool_id' => null, 'area_id' => $area['key']], CarbonImmutable::now());
        $areaName = $this->stored(AreaRecord::class)->whereKey($area['key'])->value('name');
        [, $maker] = $this->signedIn([...self::READS, Permission::ReportsSavedViewOwn, Permission::ReportsReportRunExportPersonalData]);
        $this->storage();
        $role = $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessAccessRecordView, Permission::AccessToolSessionView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $holder = $this->people->withSignIn();
        $this->give($holder, [Permission::ReportsReportRunExportPersonalData]);
        $this->assertInstanceOf(RoleGrant::class, DB::transaction(fn (): object => $this->app->make(RoleGrantService::class)->give($holder, $role, null, ActedBy::system())));
        $viewId = (string) $this->saveView($maker, ['personId' => $person->public_id])->assertStatus(201)->json('id');
        $schedule = (string) $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'accessRecordList', 'savedViewId' => $viewId, 'frequency' => 'daily', 'roleId' => $role->public_id], [...$maker, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->json('id');
        $this->useRealActors();
        $this->travel(1)->days();

        $this->runScheduled(SendReportSchedules::class);

        $runId = (string) DB::table('report_runs')->where('schedule_public_id', $schedule)->where('person_id', $holder->id)->value('public_id');
        $given = array_column((array) $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $this->signedInAgain($holder))->assertStatus(200)->json('result.rows.0.cells'), 'value', 'column');
        $this->assertSame($areaName, $given['area'], 'A holder who views areas is given the area.');
        // The levels give the area's permission with the record's own, so a holder without it for everyone is made here.
        $this->app->instance(PermissionAnswer::class, new WithheldForEveryRecord($this->app->make(PermissionAnswer::class), [Permission::AccessAreaView]));
        $this->app->forgetInstance(ReportEngine::class);
        $this->app->forgetInstance(ReportRunAnswers::class);
        // The route keeps the operation it made for the first read, with the answers of then.
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $cells = array_column((array) $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $this->signedInAgain($holder))->assertStatus(200)->json('result.rows.0.cells'), 'value', 'column');
        $this->assertNull($cells['area'], 'The send is judged for the holder who reads it, as its rows are.');
        $this->assertSame($person->display_name, $cells['person']);
    }

    public function test_a_column_that_asks_no_permission_keeps_its_cells_whatever_the_reader_lacks(): void
    {
        $person = $this->people->person();
        $sample = $this->sample(static fn (ReportQuery $query): array => [new ReportRowValues($person->publicId(), ['name' => $person->display_name, 'group' => 'Red', 'count' => 3])]);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->app->instance(PermissionAnswer::class, new WithheldForEveryRecord($this->app->make(PermissionAnswer::class), [Permission::AccessToolView, Permission::AccessAreaView, Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]));
        $this->app->forgetInstance(ReportEngine::class);
        $this->app->forgetInstance(ReportRunAnswers::class);

        $cells = array_column((array) $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $admin)->assertStatus(202)->json('result.rows.0.cells'), 'value', 'column');
        $this->assertSame([$person->display_name, 'Red', 3], [$cells['name'], $cells['group'], $cells['count']]);
    }

    public function test_a_run_costs_the_same_statements_for_one_check_as_for_fifty_one(): void
    {
        $area = $this->area($this->manager());
        $definition = $this->app->make(ReportDefinitions::class)->find('accessRecordList');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $this->entry($this->people->person(), ['tool_id' => null, 'area_id' => $area['key']], CarbonImmutable::now()->subHour());
        $query = static fn (): ReportQuery => new ReportQuery($days->today(), $days->today(), $days->now(), ['areaId' => $area['id']]);
        $before = $this->queriesOf(static fn (): array => $definition->rows($query(), 10_000));
        foreach (range(1, self::MORE_CHECKS) as $ignored) {
            $this->entry($this->people->person(), ['tool_id' => null, 'area_id' => $area['key']], CarbonImmutable::now()->subMinutes(30));
        }
        $rows = [];
        $after = $this->queriesOf(static function () use ($definition, $query, &$rows): array {
            return $rows = $definition->rows($query(), 10_000);
        });

        $this->assertCount(self::MORE_CHECKS + 1, $rows);
        $this->assertSame($before, $after, 'Fifty more checks, of fifty people, take no read of their own.');
        $this->assertCount(4, $definition->rows($query(), 3), 'A run gives its limit and one row past it.');
    }

    /**
     * Call an operation, as the base class does, forgetting the list's, the check's and the places' form
     * requests after it.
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
     * A list's item as the report's row would hold it: who, where, by which hardware, the answer, the
     * reason, the credential's type and the moment.
     *
     * @param  array<mixed>  $item  The list's item.
     * @return list<mixed>
     */
    private static function listed(array $item): array
    {
        $name = static fn (string $field): mixed => is_array($item[$field] ?? null) ? $item[$field]['name'] : null;

        return [$name('person'), $name('tool'), $name('area'), $name('hardware'), $item['allowed'], $item['reason'], $item['credentialType'], CarbonImmutable::parse((string) $item['checkedAt'])->utc()->format('Y-m-d H:i:s.u')];
    }

    /**
     * A report's row in the shape of {@see listed()}.
     *
     * @param  array<string, mixed>  $row  The row's cells by column.
     * @return list<mixed>
     */
    private static function reported(array $row): array
    {
        return [$row['person'], $row['tool'], $row['area'], $row['hardware'], $row['allowed'], $row['reason'], $row['credentialType'], CarbonImmutable::parse((string) $row['checkedAt'])->utc()->format('Y-m-d H:i:s.u')];
    }

    /**
     * A person signed in who manages tools, areas and hardware, everywhere.
     *
     * @return array<string, string>
     */
    private function manager(): array
    {
        [, $headers] = $this->signedIn([Permission::AccessToolCreate, Permission::AccessToolDelete, Permission::AccessToolEdit, Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit, Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseCreate, Permission::AccessHardwareReleaseDelete]);

        return $headers;
    }

    /**
     * A person signed in who reads the access record within one area alone, and runs reports, keeps
     * views and makes schedules everywhere.
     *
     * @param  string  $areaId  The area.
     * @return array<string, string>
     */
    private function steward(string $areaId): array
    {
        [$person, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::ReportsSavedViewOwn, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Access ? Level::View : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Steward '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $areaId)));

        return $headers;
    }

    /**
     * Make an area through the operation.
     *
     * @param  array<string, string>  $as  The manager's headers.
     * @param  ?string  $parentId  The area it goes inside; null for the top.
     * @return array{id: string, key: int}
     */
    private function area(array $as, ?string $parentId = null): array
    {
        $id = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => $parentId], $as)->assertStatus(201)->json('id');

        return ['id' => $id, 'key' => $this->stored(AreaRecord::class)->where('public_id', $id)->firstOrFail()->id];
    }

    /**
     * Make a tool through the operation.
     *
     * @param  array<string, string>  $as  The manager's headers.
     * @param  string  $areaId  Its area.
     * @return array{id: string, key: int}
     */
    private function tool(array $as, string $areaId): array
    {
        $id = (string) $this->callOperation('POST', '/api/v1/tools', ['name' => 'Tool '.$this->ids->next()->value, 'areaId' => $areaId], $as)->assertStatus(201)->json('id');

        return ['id' => $id, 'key' => $this->stored(Tool::class)->where('public_id', $id)->firstOrFail()->id];
    }

    /**
     * A reader added and set up through the operations, as an admin adds it and the reader hands in its
     * code: its id, its key's text and its key's row.
     *
     * @param  array<string, string>  $as  The manager's headers.
     * @return array{id: string, key: string, keyRow: int}
     */
    private function reader(array $as): array
    {
        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader '.$this->ids->next()->value, 'type' => 'reader'], $as)->assertStatus(201);
        $id = (string) $added->json('id');
        $hardware = $this->stored(Hardware::class)->where('public_id', $id)->firstOrFail();
        $made = DeviceKeys::make($this->app, $hardware, $this->people->person()->publicId());

        return ['id' => $id, 'key' => $made->text->text(), 'keyRow' => $made->key->id];
    }

    /**
     * Write one check to the access record, as the one decider writes it.
     *
     * @param  ?Person  $person  Whose credential it was; null for nobody on record.
     * @param  array{tool_id: ?int, area_id: ?int}  $place  Where the reader was.
     * @param  CarbonImmutable  $at  When it was answered for.
     * @param  bool  $allowed  Whether it allowed.
     * @param  ?AccessReason  $reason  Why it refused; null when it allowed.
     * @param  ?AccessCredentialType  $type  The credential's type; a badge for a person when null.
     * @param  ?int  $keyRow  The key that asked, by its row; null for none.
     * @param  AccessAction  $action  What the caller was doing.
     */
    private function entry(?Person $person, array $place, CarbonImmutable $at, bool $allowed = true, ?AccessReason $reason = null, ?AccessCredentialType $type = null, ?int $keyRow = null, AccessAction $action = AccessAction::Start): void
    {
        $this->actors->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static fn (): bool => (new AccessRecord([
            'integration_key_id' => $keyRow,
            'action' => $action,
            'person_id' => $person?->id,
            'credential_type' => $type ?? ($person === null ? null : AccessCredentialType::Badge),
            'allowed' => $allowed,
            'reason' => $reason,
            'checked_at' => $at->utc(),
            'tool_id' => $place['tool_id'],
            'area_id' => $place['area_id'],
            'agreements_not_asked' => false,
        ]))->save()));
    }

    /**
     * Save a view of the report through the operation.
     *
     * @param  array<string, string>  $as  Who saves it.
     * @param  array<string, string>  $parameters  The list's filters it keeps.
     * @param  bool  $shared  Whether others are given it.
     * @return TestResponse<Response>
     */
    private function saveView(array $as, array $parameters, bool $shared = false): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'accessRecordList', 'name' => 'Checks '.$this->ids->next()->value, 'shared' => $shared, ...($parameters === [] ? [] : ['parameters' => $parameters])], [...$as, 'Idempotency-Key' => $this->ids->next()->value]);
    }

    /**
     * Make a schedule of a saved view through the operation, sent to a role.
     *
     * @param  array<string, string>  $as  Who makes it.
     * @param  string  $viewId  The view.
     * @return TestResponse<Response>
     */
    private function schedule(array $as, string $viewId): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'accessRecordList', 'savedViewId' => $viewId, 'frequency' => 'daily', 'roleId' => $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView])->public_id], [...$as, 'Idempotency-Key' => $this->ids->next()->value]);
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
        $response = $this->callOperation('POST', '/api/v1/reports/accessRecordList/runs', $filters === [] ? [] : ['parameters' => $filters], $headers)->assertStatus(202);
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
}
