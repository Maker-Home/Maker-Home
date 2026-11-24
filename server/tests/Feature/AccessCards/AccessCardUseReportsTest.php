<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Contracts\ActorContext;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Reports\RunReportRequest;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area as AreaRecord;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Tools\Tool;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Reports\ReportDefinitions;
use App\Support\ActedBy;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Feature\Areas\AreasTestCase;
use Tests\Support\FakeActorContext;

/**
 * The two reports of how much the access card is still used (docs/design.md ACC-22, ACC-13, REP-4,
 * MEM-6), each derived from the access record at each run: the entries by card and in all at each tool
 * and area over a period, and the members on a day who never entered with the badge, with their last
 * entry by card. Only an allowed check is an entry. Both ask `access.accessRecord.view` beside the run's own
 * permission, and both are refused to a steward who holds it for some areas alone; the second gives a
 * row only of a person the caller may be shown.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 *
 * The clock is stopped at a moment of this test's own, far from where other tests write entries, so a
 * period's totals count this test's entries alone; people are looked for by their own ids.
 */
final class AccessCardUseReportsTest extends AreasTestCase
{
    /**
     * The most statements one more batch of people adds to the members without the badge: their page,
     * and the few reads of their standings, under the twenty-seven a read for each person would cost.
     */
    private const int ONE_BATCH = 12;

    private PersonFixture $people;

    private MembershipFixture $memberships;

    private MembershipDays $days;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now()->addYears(3)->addDays(random_int(1, 3000))->setTime(12, 0));
        $this->people = $this->app->make(PersonFixture::class);
        $this->memberships = $this->app->make(MembershipFixture::class);
        $this->days = $this->app->make(MembershipDays::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the run's form request after it.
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
        $this->app->forgetInstance(RunReportRequest::class);
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());

        return $response;
    }

    public function test_card_use_counts_each_place_s_allowed_entries_by_card_and_in_all_and_totals_them(): void
    {
        $admin = $this->recordReader();
        $person = $this->people->person();
        $lathe = $this->place('tool');
        $shop = $this->place('area');
        $refusedOnly = $this->place('area');
        $before = $this->place('tool');
        foreach ([AccessCredentialType::AccessCard, AccessCredentialType::AccessCard, AccessCredentialType::Badge, AccessCredentialType::Badge] as $type) {
            $this->entry($person, $type, $lathe);
        }
        $this->entry($person, AccessCredentialType::AccessCard, $lathe, allowed: false);
        $this->entry($person, AccessCredentialType::Badge, $lathe, allowed: false);
        $this->entry($person, AccessCredentialType::AccessCard, $shop, CarbonImmutable::now()->subDays(2));
        $this->entry($person, AccessCredentialType::AccessCard, $refusedOnly, allowed: false);
        $this->entry($person, AccessCredentialType::AccessCard, $before, CarbonImmutable::now()->subDays(3));
        $this->entry($person, AccessCredentialType::AccessCard, ['tool_id' => null, 'area_id' => null]);
        $this->entry($person, AccessCredentialType::AccessCard, $lathe, action: AccessAction::Ask);
        $this->entry($person, AccessCredentialType::AccessCard, $refusedOnly, action: AccessAction::Ask);

        $response = $this->runReport('accessCardUse', ['from' => $this->day(-2), 'to' => $this->day(0)], $admin)->assertStatus(202);

        $this->assertAnswersAsDeclared($response);
        $rows = $this->rowsByPlace($response);
        $names = [$lathe['name'], $shop['name']];
        sort($names);
        $this->assertSame($names, array_keys($rows), 'A place with only a refused entry, or none in the period, is not a row.');
        $this->assertSame(['cardEntries' => 2, 'entries' => 4, 'cardShare' => 50], ApiTestCase::withoutTags($rows[$lathe['name']]), 'Two badges are entries; a refused check and an ask are not.');
        $this->assertSame(['cardEntries' => 1, 'entries' => 1, 'cardShare' => 100], ApiTestCase::withoutTags($rows[$shop['name']]), 'The period\'s first day is counted whole.');
        $this->assertSame([['column' => 'cardEntries', 'value' => 3, 'currency' => null], ['column' => 'entries', 'value' => 5, 'currency' => null]], ApiTestCase::withoutTags($response->json('result.totals')), 'The totals head it, an entry at no place left out.');
    }

    public function test_members_without_the_badge_lists_each_member_with_no_badge_entry_and_their_last_card_entry(): void
    {
        $admin = $this->recordReader();
        $place = $this->place('area');
        $cardOnly = $this->member();
        $this->entry($cardOnly, AccessCredentialType::AccessCard, $place, CarbonImmutable::now()->subDays(5));
        $this->entry($cardOnly, AccessCredentialType::AccessCard, $place, CarbonImmutable::now()->subDays(2));
        $this->entry($cardOnly, AccessCredentialType::AccessCard, $place, CarbonImmutable::now()->subDay(), allowed: false);
        $this->entry($cardOnly, AccessCredentialType::Badge, $place, allowed: false);
        $this->entry($cardOnly, AccessCredentialType::Badge, $place, action: AccessAction::Ask);
        $this->entry($cardOnly, AccessCredentialType::AccessCard, $place, CarbonImmutable::now()->subHour(), action: AccessAction::Ask);
        $badgeOnce = $this->member();
        $this->entry($badgeOnce, AccessCredentialType::AccessCard, $place);
        $this->entry($badgeOnce, AccessCredentialType::Badge, $place, CarbonImmutable::now()->subDays(30));
        $neverCame = $this->member();
        $inGrace = $this->memberships->inGrace()->person_id;
        $lapsed = $this->memberships->lapsed()->person_id;
        $nonmember = $this->people->person();
        $suspended = $this->people->suspended();
        $this->memberships->inGoodStanding(holder: $suspended);

        $response = $this->runReport('membersWithoutBadge', ['on' => $this->day(0)], $admin)->assertStatus(202);

        $this->assertAnswersAsDeclared($response);
        $rows = $this->rowsByPerson($response);
        $this->assertSame(['displayName' => $cardOnly->display_name, 'lastCardEntry' => $this->day(-2)], ApiTestCase::withoutTags($rows[$cardOnly->public_id] ?? null), 'A refused check is no entry, by card or by badge, and an ask is none either.');
        $this->assertSame(['displayName' => $neverCame->display_name, 'lastCardEntry' => null], ApiTestCase::withoutTags($rows[$neverCame->public_id] ?? null), 'A member with no entry at all is listed, with none.');
        $this->assertArrayHasKey($this->publicIdOf($inGrace), $rows, 'A member in grace is listed.');
        $this->assertArrayNotHasKey($badgeOnce->public_id, $rows, 'One entry by badge is enough.');
        foreach (['lapsed' => $this->publicIdOf($lapsed), 'nonmember' => $nonmember->public_id, 'suspended' => $suspended->public_id] as $what => $id) {
            $this->assertArrayNotHasKey($id, $rows, "A {$what} person is not listed.");
        }
    }

    public function test_members_without_the_badge_takes_the_day_s_standing_and_entries_up_to_the_day_s_end(): void
    {
        $admin = $this->recordReader();
        $place = $this->place('area');
        $lapsedNow = $this->publicIdOf($this->memberships->lapsed()->person_id);
        $goodNow = $this->member();
        $badgeLater = $this->publicIdOf($this->memberships->lapsed()->person_id);
        $this->entry($this->person($badgeLater), AccessCredentialType::AccessCard, $place, CarbonImmutable::now()->subDays(41));
        $this->entry($this->person($badgeLater), AccessCredentialType::Badge, $place, CarbonImmutable::now()->subDays(39));

        $then = $this->rowsByPerson($this->runReport('membersWithoutBadge', ['on' => $this->day(-40)], $admin)->assertStatus(202));
        $now = $this->rowsByPerson($this->runReport('membersWithoutBadge', ['on' => $this->day(0)], $admin)->assertStatus(202));

        $this->assertArrayHasKey($lapsedNow, $then, 'In good standing on the day, though lapsed today.');
        $this->assertArrayNotHasKey($goodNow->public_id, $then, 'Not yet a member on the day.');
        $this->assertSame($this->day(-41), ($then[$badgeLater] ?? [])['lastCardEntry'] ?? null, 'The badge was first used after the day\'s end.');
        $this->assertArrayNotHasKey($lapsedNow, $now);
        $this->assertArrayHasKey($goodNow->public_id, $now);
    }

    #[Group('slow')]
    public function test_each_report_asks_the_record_s_permission_and_the_run_s_of_a_person_and_of_a_key_alike(): void
    {
        $members = $this->admin([Permission::MembersPersonView, Permission::ReportsMetricView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView]);
        $noRun = $this->admin([Permission::AccessAccessCardView, Permission::AccessAccessRecordView, Permission::AccessAreaView, Permission::AccessBadgeEnrollmentView, Permission::AccessHardwareView, Permission::AccessHardwareReleaseView, Permission::AccessToolView, Permission::AccessToolSessionView, Permission::MembersPersonView, Permission::MembersMembershipView]);
        $maker = $this->admin(self::everyPermissionOf([Area::Access, Area::System, Area::Members, Area::Reports]));
        $expires = ['expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\\TH:i:s\\Z')];
        $key = $this->withKey($this->makeKey($maker['headers'], ['access.accessRecord.view', 'access.toolSession.view', 'reports.report.view', 'reports.reportRun.create', 'reports.reportRun.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.membership.view', 'members.freeMonthGrant.view', 'reports.reportRun.exportPersonalData'], $expires)['key']);
        $keyWithoutExport = $this->withKey($this->makeKey($maker['headers'], ['access.accessRecord.view', 'access.toolSession.view', 'reports.report.view', 'reports.reportRun.create', 'reports.reportRun.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.membership.view', 'members.freeMonthGrant.view'], $expires)['key']);
        $member = $this->member();
        $bodies = ['accessCardUse' => ['from' => $this->day(-1), 'to' => $this->day(0)], 'membersWithoutBadge' => ['on' => $this->day(0)]];

        foreach ($bodies as $report => $body) {
            $this->runReport($report, $body, $members['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.accessRecord.view');
            $this->runReport($report, $body, $noRun['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'reports.reportRun.create');
            $this->assertNotContains($report, $this->catalogue($members['headers']), 'Not in the catalogue of a caller without the record\'s permission.');
            $this->assertContains($report, $this->catalogue($this->recordReader()), 'In the catalogue of one with it.');
            $this->runReport($report, $body, $key)->assertStatus(202);
        }
        $this->assertArrayHasKey($member->public_id, $this->rowsByPerson($this->runReport('membersWithoutBadge', $bodies['membersWithoutBadge'], $key)), 'A key given the permissions is given the rows.');
        $this->runReport('accessCardUse', $bodies['accessCardUse'], $keyWithoutExport)->assertStatus(202);
        $this->runReport('membersWithoutBadge', $bodies['membersWithoutBadge'], $keyWithoutExport)->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
    }

    public function test_a_steward_of_some_areas_is_refused_both_and_does_not_see_them_in_the_catalogue(): void
    {
        $steward = $this->limitedReader($this->place('area')['id']);
        $bodies = ['accessCardUse' => ['from' => $this->day(-1), 'to' => $this->day(0)], 'membersWithoutBadge' => ['on' => $this->day(0)]];

        foreach ($bodies as $report => $body) {
            $this->runReport($report, $body, $steward)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.accessRecord.view');
            $this->assertNotContains($report, $this->catalogue($steward), 'Not in the catalogue of a steward of some areas.');
        }
    }

    public function test_a_person_the_caller_may_not_be_shown_is_held_back(): void
    {
        $member = $this->member();
        $withoutNames = $this->admin([Permission::AccessAccessCardView, Permission::AccessAccessRecordView, Permission::AccessAreaView, Permission::AccessBadgeEnrollmentView, Permission::AccessHardwareView, Permission::AccessHardwareReleaseView, Permission::AccessToolView, Permission::AccessToolSessionView, Permission::ReportsMetricView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData]);

        $given = $this->runReport('membersWithoutBadge', ['on' => $this->day(0)], $withoutNames['headers'])->assertStatus(202);

        $this->assertArrayNotHasKey($member->public_id, $this->rowsByPerson($given), 'A caller who sees no name and no account is given no row.');
        $this->assertArrayHasKey($member->public_id, $this->rowsByPerson($this->runReport('membersWithoutBadge', ['on' => $this->day(0)], $this->recordReader())));
    }

    #[Group('slow')]
    public function test_each_report_reads_in_the_same_statements_for_a_day_or_a_year_and_for_three_people_or_thirty(): void
    {
        $place = $this->place('area');
        for ($n = 0; $n < 3; $n++) {
            $this->entry($this->member(), AccessCredentialType::AccessCard, $place);
        }
        $use = [
            'a day' => $this->statementsOf('accessCardUse', $this->day(0), $this->day(0)),
            'a year' => $this->statementsOf('accessCardUse', $this->day(-365), $this->day(0)),
        ];
        // The first read of standing in a process asks once whether the table of grace extensions is there,
        // so the report is read once before its statements are counted.
        $this->statementsOf('membersWithoutBadge', $this->day(0), $this->day(0));
        $without = [
            'today' => $this->statementsOf('membersWithoutBadge', $this->day(0), $this->day(0)),
            'a year ago' => $this->statementsOf('membersWithoutBadge', $this->day(-365), $this->day(-365)),
        ];
        for ($n = 0; $n < 27; $n++) {
            $person = $this->member();
            $this->entry($person, AccessCredentialType::AccessCard, $this->place('tool'), CarbonImmutable::now()->subDays(200));
            $this->entry($person, AccessCredentialType::Badge, $place, CarbonImmutable::now()->subDays(100), allowed: false);
        }

        $this->assertSame(['a day' => 1, 'a year' => 1, 'a year, thirty people' => 1], ApiTestCase::withoutTags([...$use, 'a year, thirty people' => $this->statementsOf('accessCardUse', $this->day(-365), $this->day(0))]), 'One statement, whatever the period or the places.');
        $this->assertSame($without['today'], $without['a year ago'], 'A past day reads as today does.');
        // People other tests left are read too, a batch at a time, so the twenty-seven may begin one more batch.
        $this->assertLessThanOrEqual($without['today'] + self::ONE_BATCH, $this->statementsOf('membersWithoutBadge', $this->day(0), $this->day(0)), 'At most one more batch, and not one read for each person.');
    }

    /**
     * How many statements a report's rows take for some days.
     *
     * @param  string  $report  Its key.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     */
    private function statementsOf(string $report, string $from, string $to): int
    {
        $definition = $this->app->make(ReportDefinitions::class)->find($report);
        $this->assertNotNull($definition);
        $query = new ReportQuery($from, $to, $this->days->momentOf($to));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $definition->rows($query, 1000);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * An admin who reads the access record, runs reports and sees people's names and accounts.
     *
     * @return array<string, string> Their headers.
     */
    private function recordReader(): array
    {
        return $this->admin([Permission::AccessAccessCardView, Permission::AccessAccessRecordView, Permission::AccessAreaView, Permission::AccessBadgeEnrollmentView, Permission::AccessHardwareView, Permission::AccessHardwareReleaseView, Permission::AccessToolView, Permission::AccessToolSessionView, Permission::MembersPersonView, Permission::ReportsMetricView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView])['headers'];
    }

    /**
     * A steward who reads the access record within one area alone, and runs reports and sees people's
     * names and accounts everywhere.
     *
     * @param  string  $areaId  The area.
     * @return array<string, string> Their headers.
     */
    private function limitedReader(string $areaId): array
    {
        $signedIn = $this->callers->admin();
        $grants = $this->app->make(RoleGrantService::class);
        $roles = $this->app->make(RoleService::class);
        $steward = $roles->create(new RoleDefinition('Steward '.$this->ids->next()->value, [Permission::AccessAccessCardView, Permission::AccessAccessRecordView]));
        $this->assertInstanceOf(RoleGrant::class, $grants->give($signedIn['person'], $steward, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $areaId)));
        $viewer = $roles->create(new RoleDefinition('Viewer '.$this->ids->next()->value, [Permission::MembersPersonView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData, Permission::MembersMembershipView]));
        $this->assertInstanceOf(RoleGrant::class, $grants->give($signedIn['person'], $viewer, null, ActedBy::system()));

        return $signedIn['headers'];
    }

    /**
     * A member in good standing today.
     */
    private function member(): Person
    {
        $person = $this->people->person();
        $this->memberships->inGoodStanding(holder: $person);

        return $person;
    }

    /**
     * A tool or an area made through its operation, with its id, its name and the columns an entry
     * there names it by.
     *
     * @param  string  $type  `tool` or `area`.
     * @return array{id: string, name: string, tool_id: ?int, area_id: ?int}
     */
    private function place(string $type): array
    {
        $manager = $this->admin(self::everyPermissionOf([Area::Access]))['headers'];
        $id = $type === 'tool' ? $this->tool($manager) : $this->area($manager);
        $record = $type === 'tool' ? $this->stored(Tool::class)->where('public_id', $id)->firstOrFail() : $this->stored(AreaRecord::class)->where('public_id', $id)->firstOrFail();

        return ['id' => $id, 'name' => (string) $record->getAttribute('name'), 'tool_id' => $type === 'tool' ? $record->id : null, 'area_id' => $type === 'area' ? $record->id : null];
    }

    /**
     * Write one check to the access record, as the one decider writes it.
     *
     * @param  Person  $person  Whose credential it was.
     * @param  AccessCredentialType  $type  Its type.
     * @param  array{tool_id: ?int, area_id: ?int}  $place  Where the reader was.
     * @param  ?CarbonImmutable  $at  When; now when null.
     * @param  bool  $allowed  Whether it allowed.
     * @param  AccessAction  $action  What the caller was doing: an ask is no entry.
     */
    private function entry(Person $person, AccessCredentialType $type, array $place, ?CarbonImmutable $at = null, bool $allowed = true, AccessAction $action = AccessAction::Start): void
    {
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        DB::transaction(static fn (): bool => (new AccessRecord([
            'action' => $action,
            'person_id' => $person->id,
            'credential_type' => $type,
            'allowed' => $allowed,
            'reason' => $allowed ? null : AccessReason::BadgeExpired,
            'checked_at' => ($at ?? CarbonImmutable::now())->utc(),
            'tool_id' => $place['tool_id'],
            'area_id' => $place['area_id'],
            'agreements_not_asked' => false,
        ]))->save());
    }

    /**
     * Run a report through its operation.
     *
     * @param  string  $report  Its key.
     * @param  array<string, string>  $body  The day or the period.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function runReport(string $report, array $body, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $body, $as);
    }

    /**
     * The keys of the reports in a caller's catalogue.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<mixed>
     */
    private function catalogue(array $as): array
    {
        return array_column((array) $this->callOperation('GET', '/api/v1/reports', null, $as)->assertStatus(200)->json('items'), 'key');
    }

    /**
     * A run's rows, each a place's counts, by the place's name.
     *
     * @param  TestResponse<Response>  $response  The run's answer.
     * @return array<string, array<string, mixed>>
     */
    private function rowsByPlace(TestResponse $response): array
    {
        $rows = [];
        foreach ((array) $response->json('result.rows') as $row) {
            $cells = array_column($row['cells'], 'value', 'column');
            $rows[(string) $cells['place']] = array_diff_key($cells, ['place' => true]);
        }

        return $rows;
    }

    /**
     * A run's rows, each a person's cells, by the person's id.
     *
     * @param  TestResponse<Response>  $response  The run's answer.
     * @return array<string, array<string, mixed>>
     */
    private function rowsByPerson(TestResponse $response): array
    {
        $response->assertStatus(202);
        $rows = [];
        foreach ((array) $response->json('result.rows') as $row) {
            $rows[(string) $row['personId']] = array_column($row['cells'], 'value', 'column');
        }

        return $rows;
    }

    /**
     * A day some days from today, `Y-m-d`; a negative count goes back.
     *
     * @param  int  $days  How many days on.
     */
    private function day(int $days): string
    {
        return $this->days->dayOf(CarbonImmutable::now()->addDays($days));
    }

    /**
     * A person's id, by their row key.
     *
     * @param  int  $key  The row key.
     */
    private function publicIdOf(int $key): string
    {
        return $this->person($key)->public_id;
    }

    /**
     * A person, by their id or row key.
     *
     * @param  string|int  $id  The id or the row key.
     */
    private function person(string|int $id): Person
    {
        return is_int($id) ? $this->stored(Person::class)->whereKey($id)->firstOrFail() : $this->stored(Person::class)->where('public_id', $id)->firstOrFail();
    }
}
