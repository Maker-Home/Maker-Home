<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\RateLimits\SecurityEventType;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Certifications\CertificationPermissionApart;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Areas\Areas;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\CertificationSources;
use App\Services\Certifications\CertificationStandings;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\HoldingUses;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Services\RateLimits\SecurityEvents;
use App\Services\Reports\ReportDefinitions;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationFacts;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\HoldingRef;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;

/**
 * The two reports of system and security (docs/design.md REP-4, SEC-7, SEC-28, PRM-8): the refusals and
 * limits counted in a period, each type and rate limit class with its refusals added up over the events
 * last counted in the period and the sources they came from, naming no subject; and every role given that
 * counts now, then every one stopped by training (PRM-7), with its person, what it is limited to, whether
 * it counts, the training it needs and since when, the day a holding due to stop stops and the training
 * due on it, when it was given and last used, an ended one left out and a holder whose name the caller
 * may not see in no row, stopped or counting; after them every certification held that carries a permission
 * and counts now, with its source, where it gives, its days and its last use, shown only to a caller who
 * sees every holding, and none that carries nothing, has expired or is revoked; the row limit cuts across
 * all, the statements read stay the same for more holdings, and a caller who does not view every role given
 * is refused it.
 *
 * The clock is stopped at a moment of this test's own, far from where other tests count, so a period's
 * events are this test's alone; holdings are looked for by their person's id.
 */
final class SecurityReportsTest extends ReportsTestCase
{
    /** How many days a certification given now is valid for, fewer than the days before its end that renewal opens, so it is due for renewal at once. */
    private const int DUE_AT_ONCE = 5;

    private MembershipDays $days;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->days = $this->app->make(MembershipDays::class);
        $this->travelTo(CarbonImmutable::now()->addYears(5)->addDays(random_int(1, 3000))->setTime(12, 0));
    }

    public function test_security_events_add_up_each_type_s_rows_last_counted_in_the_period_and_name_no_subject(): void
    {
        $events = $this->app->make(SecurityEvents::class);
        $old = 'old-'.$this->ids->next()->value;
        $first = 'first-'.$this->ids->next()->value;
        $second = 'second-'.$this->ids->next()->value;
        $this->travel(-3)->days();
        $events->countOverLimit(RateLimitClass::Admin, CountedBy::Address, $old, CarbonImmutable::now()->addMinute());
        $this->travel(3)->days();
        $ends = CarbonImmutable::now()->addMinute();
        foreach ([$first, $first, $first, $second] as $subject) {
            $events->countOverLimit(RateLimitClass::Admin, CountedBy::Address, $subject, $ends);
        }
        $events->countOverLimit(RateLimitClass::SignIn, CountedBy::Address, $first, $ends);
        $events->countRefusal(SecurityEventType::WrongPassword, $first);
        $events->countRefusal(SecurityEventType::WrongPassword, $first);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemBlockedAddressView, Permission::SystemSecurityEventView]);

        $response = $this->runReport('securityEvents', ['from' => $this->day(-1), 'to' => $this->day(0), 'comparePrevious' => true], $admin);

        $this->assertSame([
            ['type' => 'Over a rate limit', 'rateLimit' => 'admin', 'refusals' => 4, 'sources' => 2],
            ['type' => 'Wrong password', 'rateLimit' => null, 'refusals' => 2, 'sources' => 1],
            ['type' => 'Over a rate limit', 'rateLimit' => 'signIn', 'refusals' => 1, 'sources' => 1],
        ], $this->rows($response), 'A row last counted before the period is left out.');
        $this->assertSame([['column' => 'refusals', 'value' => 1, 'currency' => null], ['column' => 'sources', 'value' => 1, 'currency' => null]], self::withoutTags($response->json('result.previousTotals')), 'The period before counts the older row.');
        foreach ([$old, $first, $second] as $subject) {
            $this->assertStringNotContainsString($subject, (string) $response->getContent(), 'No subject is named.');
        }
    }

    public function test_admin_roles_lists_each_role_given_that_counts_with_its_limit_and_last_use_and_leaves_out_an_ended_one(): void
    {
        $area = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(Areas::class)->create('Shop '.$this->ids->next()->value, null, null));
        $this->assertInstanceOf(Area::class, $area);
        $holder = $this->people->person();
        $steward = $this->role([Permission::AccessToolView]);
        $short = $this->role([Permission::AccessToolView]);
        $grants = $this->app->make(RoleGrantService::class);
        $given = $grants->give($holder, $steward, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $area->public_id));
        $this->assertInstanceOf(RoleGrant::class, $given);
        $this->assertInstanceOf(RoleGrant::class, $grants->give($holder, $short, CarbonImmutable::now()->addDay(), ActedBy::system()));
        $this->travel(2)->days();
        $this->app->make(HoldingUses::class)->stamp($holder->publicId(), [HoldingRef::roleGrant($given->id)]);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData, Permission::AccessAreaView]);
        [, $areaBlind] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);
        [, $nameless] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::ReportsReportRunExportPersonalData]);

        $response = $this->runReport('adminRoles', [], $admin);

        $rows = array_values(array_filter((array) $response->json('result.rows'), static fn (array $row): bool => $row['personId'] === $holder->public_id));
        $this->assertCount(1, $rows, 'A role that has ended is left out.');
        $this->assertSame([
            'person' => $holder->display_name,
            'source' => 'Role',
            'role' => $steward->name,
            'certification' => null,
            'limitedTo' => 'Area',
            'area' => $area->name,
            'course' => null,
            'mailingList' => null,
            'status' => 'Counts',
            'training' => null,
            'stoppedOn' => null,
            'stopsOn' => null,
            'trainingDue' => null,
            'givenOn' => $this->day(-2),
            'endsOn' => null,
            'lastUsed' => $this->day(0),
        ], ApiTestCase::withoutTags(array_column((array) $rows[0]['cells'], 'value', 'column')));
        $blind = array_values(array_filter((array) $this->runReport('adminRoles', [], $areaBlind)->json('result.rows'), static fn (array $row): bool => $row['personId'] === $holder->public_id));
        $cells = array_column((array) $blind[0]['cells'], 'value', 'column');
        $this->assertSame(['Area', null], [$cells['limitedTo'], $cells['area']], 'A reader who does not see areas is told the role is limited to an area, and not which.');
        $this->assertNotContains($holder->public_id, array_column((array) $this->runReport('adminRoles', [], $nameless)->json('result.rows'), 'personId'), 'A holder whose name the caller may not see is in no row.');
    }

    public function test_admin_roles_lists_the_roles_stopped_by_training_after_those_that_count_with_the_training_and_the_day(): void
    {
        $expiring = $this->certification(30);
        $forever = $this->certification(null);
        $needsOne = $this->roleNeeding([Permission::AccessToolView], [$expiring]);
        $needsTwo = $this->roleNeeding([Permission::AccessToolView], [$expiring, $forever]);
        $globalAdmin = $this->roleNeeding([Permission::SystemGlobalAdmin], [$forever]);
        [$expired, $revoked, $neverHeld, $halfway, $counting, $keeper, $ended] = array_map(fn (int $each): Person => $this->people->person(), range(1, 7));
        $grants = $this->app->make(RoleGrantService::class);
        foreach ([$expired, $revoked, $neverHeld, $counting] as $holder) {
            $this->assertInstanceOf(RoleGrant::class, $grants->give($holder, $needsOne, null, ActedBy::system()));
        }
        $this->assertInstanceOf(RoleGrant::class, $grants->give($halfway, $needsTwo, null, ActedBy::system()));
        $this->assertInstanceOf(RoleGrant::class, $grants->give($keeper, $globalAdmin, null, ActedBy::system()));
        $this->assertInstanceOf(RoleGrant::class, $grants->give($ended, $needsOne, CarbonImmutable::now()->addDay(), ActedBy::system()));
        $first = [];
        foreach ([$expired, $revoked, $halfway, $counting, $ended] as $holder) {
            $first[$holder->public_id] = $this->grantTo($holder, $expiring);
        }
        $this->travel(1)->days();
        $this->app->make(CertificationHoldings::class)->revoke($first[$revoked->public_id], ActedBy::system(), 'Not safe at the bench.');
        $this->travel(30)->days();
        $this->grantTo($counting, $expiring);
        $this->grantTo($halfway, $expiring);
        $ours = [$expired, $revoked, $neverHeld, $halfway, $counting, $keeper, $ended];
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);

        $rows = $this->rowsOf($this->runReport('adminRoles', [], $admin), $ours);

        $this->assertSame([$counting->public_id, $keeper->public_id, $expired->public_id, $revoked->public_id, $neverHeld->public_id, $halfway->public_id], array_keys($rows), 'Those that count, oldest first, then those stopped, oldest first; an ended one in neither.');
        $training = static fn (array $row): array => [$row['status'], $row['training'], $row['stoppedOn']];
        $this->assertSame(['Counts', null, null], $training($rows[$counting->public_id]), 'A renewed holding counts and needs nothing.');
        $this->assertSame(['Counts', $forever->name.' (never held)', null], $training($rows[$keeper->public_id]), 'A role that carries the global admin permission keeps working and names what it lacks.');
        $this->assertSame(['Stopped by training', $expiring->name.' (expired)', $this->day(-1)], $training($rows[$expired->public_id]), 'Stopped the day after its last valid day.');
        $this->assertSame(['Stopped by training', $expiring->name.' (revoked)', $this->day(-30)], $training($rows[$revoked->public_id]), 'Stopped the day it was revoked.');
        $this->assertSame(['Stopped by training', $expiring->name.' (never held)', null], $training($rows[$neverHeld->public_id]), 'Never held, it has no day.');
        $this->assertSame(['Stopped by training', $forever->name.' (never held)', null], $training($rows[$halfway->public_id]), 'Of two it needs, only the one missing is named.');
        $this->assertSame($needsOne->name, $rows[$expired->public_id]['role']);

        $this->grantTo($expired, $expiring);
        $renewed = $this->rowsOf($this->runReport('adminRoles', [], $admin), [$expired, $counting]);

        $this->assertSame([$expired->public_id, $counting->public_id], array_keys($renewed), 'A renewal moves the row back among those that count, in its place by age.');
        $this->assertSame(['Counts', null, null], $training($renewed[$expired->public_id]));
    }

    public function test_a_role_stopped_by_training_is_shown_only_to_a_caller_who_sees_its_holder_and_its_limit_only_with_the_area(): void
    {
        $area = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(Areas::class)->create('Bench '.$this->ids->next()->value, null, null));
        $this->assertInstanceOf(Area::class, $area);
        $needed = $this->certification(null);
        $holder = $this->people->person();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($holder, $this->roleNeeding([Permission::AccessToolView], [$needed]), null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $area->public_id)));
        $seeing = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData];
        [, $admin] = $this->signedIn([...$seeing, Permission::AccessAreaView]);
        [, $areaBlind] = $this->signedIn($seeing);
        [, $nameless] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::ReportsReportRunExportPersonalData]);
        $key = $this->key([...$seeing, Permission::AccessAreaView]);

        foreach (['A person' => $admin, 'A key' => $key] as $who => $as) {
            $row = $this->rowsOf($this->runReport('adminRoles', [], $as), [$holder])[$holder->public_id] ?? null;
            $this->assertNotNull($row, $who.' who holds the permissions sees the row.');
            $this->assertSame(['Area', $area->name, 'Stopped by training', $needed->name.' (never held)'], [$row['limitedTo'], $row['area'], $row['status'], $row['training']], $who);
        }
        $blind = $this->rowsOf($this->runReport('adminRoles', [], $areaBlind), [$holder])[$holder->public_id];
        $this->assertSame(['Area', null, 'Stopped by training'], [$blind['limitedTo'], $blind['area'], $blind['status']], 'A reader who does not see areas is not told which.');
        $this->assertSame([], $this->rowsOf($this->runReport('adminRoles', [], $nameless), [$holder]), 'A holder whose name the caller may not see is in no row.');
    }

    public function test_the_row_limit_cuts_across_the_roles_that_count_and_those_stopped(): void
    {
        $needed = $this->certification(null);
        $role = $this->roleNeeding([Permission::AccessToolView], [$needed]);
        [$first, $last] = [$this->people->person(), $this->people->person()];
        $grants = $this->app->make(RoleGrantService::class);
        foreach ([$first, $last] as $holder) {
            $this->assertInstanceOf(RoleGrant::class, $grants->give($holder, $role, null, ActedBy::system()));
        }
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);
        $holdings = $this->app->make(RoleHoldings::class);
        $this->settings->set(ReportsSettings::ROW_LIMIT, $holdings->current()->count() + $holdings->stopped()->count() - 1);

        $response = $this->runReport('adminRoles', [], $admin);

        $this->assertTrue($response->json('result.truncated'));
        $this->assertSame([$first->public_id], array_keys($this->rowsOf($response, [$first, $last])), 'The last stopped holding is past the limit.');
    }

    public function test_admin_roles_gives_the_day_a_counting_role_due_to_stop_stops_and_the_training_due_on_it(): void
    {
        $due = $this->certification(self::DUE_AT_ONCE);
        $holder = $this->people->person();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($holder, $this->roleNeeding([Permission::AccessToolView], [$due]), null, ActedBy::system()));
        $this->grantTo($holder, $due);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);

        $row = $this->rowsOf($this->runReport('adminRoles', [], $admin), [$holder])[$holder->public_id];

        $this->assertSame(['Counts', $this->day(self::DUE_AT_ONCE), $due->name], [$row['status'], $row['stopsOn'], $row['trainingDue']]);
    }

    public function test_admin_roles_names_both_certifications_due_on_the_same_day_in_the_order_the_list_gives_them(): void
    {
        $first = $this->certification(self::DUE_AT_ONCE);
        $second = $this->certification(self::DUE_AT_ONCE);
        $holder = $this->people->person();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($holder, $this->roleNeeding([Permission::AccessToolView], [$first, $second]), null, ActedBy::system()));
        $this->grantTo($holder, $second);
        $this->grantTo($holder, $first);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);

        $row = $this->rowsOf($this->runReport('adminRoles', [], $admin), [$holder])[$holder->public_id];

        $this->assertSame([$this->day(self::DUE_AT_ONCE), $first->name.', '.$second->name], [$row['stopsOn'], $row['trainingDue']]);
    }

    public function test_admin_roles_gives_no_stop_day_to_a_counting_role_with_nothing_due_nor_to_one_stopped_with_nothing_due(): void
    {
        $lasting = $this->certification(null);
        $missing = $this->certification(null);
        [$counting, $stopped] = [$this->people->person(), $this->people->person()];
        $grants = $this->app->make(RoleGrantService::class);
        $this->assertInstanceOf(RoleGrant::class, $grants->give($counting, $this->roleNeeding([Permission::AccessToolView], [$lasting]), null, ActedBy::system()));
        $this->assertInstanceOf(RoleGrant::class, $grants->give($stopped, $this->roleNeeding([Permission::AccessToolView], [$missing]), null, ActedBy::system()));
        $this->grantTo($counting, $lasting);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);

        $rows = $this->rowsOf($this->runReport('adminRoles', [], $admin), [$counting, $stopped]);

        $this->assertSame(['Counts', null, null], [$rows[$counting->public_id]['status'], $rows[$counting->public_id]['stopsOn'], $rows[$counting->public_id]['trainingDue']]);
        $this->assertSame(['Stopped by training', null, null], [$rows[$stopped->public_id]['status'], $rows[$stopped->public_id]['stopsOn'], $rows[$stopped->public_id]['trainingDue']]);
    }

    public function test_admin_roles_gives_the_stop_day_of_a_role_that_carries_the_global_admin_permission_as_of_any_other(): void
    {
        $due = $this->certification(self::DUE_AT_ONCE);
        $keeper = $this->people->person();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($keeper, $this->roleNeeding([Permission::SystemGlobalAdmin], [$due]), null, ActedBy::system()));
        $this->grantTo($keeper, $due);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);

        $row = $this->rowsOf($this->runReport('adminRoles', [], $admin), [$keeper])[$keeper->public_id];

        $this->assertSame(['Counts', $this->day(self::DUE_AT_ONCE), $due->name], [$row['status'], $row['stopsOn'], $row['trainingDue']]);
    }

    public function test_admin_roles_is_refused_to_a_caller_who_does_not_view_every_role_given(): void
    {
        [, $without] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);

        $this->callOperation('POST', '/api/v1/reports/adminRoles/runs', [], $without)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::SystemRoleView, Permission::SystemRoleMineView->value);
    }

    public function test_admin_roles_reads_the_same_statements_for_more_holdings_that_count_and_more_stopped(): void
    {
        $needed = $this->certification(null);
        $stops = $this->roleNeeding([Permission::AccessToolView], [$needed]);
        $counts = $this->roleNeeding([Permission::AccessToolView], []);
        $dueOne = $this->certification(self::DUE_AT_ONCE);
        $due = $this->roleNeeding([Permission::AccessToolView], [$dueOne]);
        $more = 3;
        $this->roomInOneBatch($counts, $stops, $more + 1);
        $grants = $this->app->make(RoleGrantService::class);
        $this->giveDue($grants, $due, $dueOne);
        $definition = $this->app->make(ReportDefinitions::class)->find('adminRoles');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $query = new ReportQuery($days->today(), $days->today(), $days->now());
        $definition->rows($query, 100_000);
        $few = $this->statementsOf(static fn (): array => $definition->rows($query, 100_000));
        foreach (range(1, $more) as $each) {
            $this->assertInstanceOf(RoleGrant::class, $grants->give($this->people->person(), $stops, null, ActedBy::system()));
            $this->giveDue($grants, $due, $dueOne);
        }

        $this->assertSame($few, $this->statementsOf(static fn (): array => $definition->rows($query, 100_000)), 'More holdings, counting, due to stop or stopped, take no read of their own.');
    }

    public function test_admin_roles_lists_each_certification_that_carries_a_permission_and_counts_after_the_roles_with_its_source(): void
    {
        $area = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(Areas::class)->create('Shop '.$this->ids->next()->value, null, null));
        $this->assertInstanceOf(Area::class, $area);
        [$roleHolder, $holder, $limited, $nothingHolder, $expiredHolder, $revokedHolder] = array_map(fn (int $each): Person => $this->people->person(), range(1, 6));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($roleHolder, $this->role([Permission::AccessToolView]), null, ActedBy::system()));
        $everywhere = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView], validityDays: 30);
        $withinArea = $this->carrying([Permission::AccessToolView], PermissionsWithin::Area, $area);
        $nothing = $this->carrying([]);
        $this->grantTo($expiredHolder, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView], validityDays: 1));
        $this->travel(1)->days();
        $this->grantTo($holder, $everywhere);
        $this->grantTo($limited, $withinArea);
        $this->grantTo($nothingHolder, $nothing);
        $this->app->make(CertificationHoldings::class)->revoke($this->grantTo($revokedHolder, $everywhere), ActedBy::system(), 'Not safe at the bench.');
        $ours = [$roleHolder, $holder, $limited, $nothingHolder, $expiredHolder, $revokedHolder];
        $seeing = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData, Permission::AccessAreaView];
        [, $admin] = $this->signedIn([...$seeing, Permission::CertificationsCertificationHoldingView]);
        [, $holdingsBlind] = $this->signedIn($seeing);
        [, $nameless] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::ReportsReportRunExportPersonalData, Permission::CertificationsCertificationHoldingView]);

        $rows = $this->rowsOf($this->runReport('adminRoles', [], $admin), $ours);

        $this->assertSame($roleHolder->public_id, array_key_first($rows), 'The roles come first.');
        $this->assertEqualsCanonicalizing([$roleHolder->public_id, $holder->public_id, $limited->public_id], array_keys($rows), 'A certification that carries nothing, one expired and one revoked are in no row.');
        $this->assertSame(['Role', null], [$rows[$roleHolder->public_id]['source'], $rows[$roleHolder->public_id]['certification']]);
        $this->assertSame([
            'person' => $holder->display_name,
            'source' => 'Certification',
            'role' => null,
            'certification' => $everywhere->name,
            'limitedTo' => null,
            'area' => null,
            'course' => null,
            'mailingList' => null,
            'status' => 'Counts',
            'training' => null,
            'stoppedOn' => null,
            'stopsOn' => null,
            'trainingDue' => null,
            'givenOn' => $this->day(0),
            'endsOn' => $this->day(29),
            'lastUsed' => null,
        ], $rows[$holder->public_id]);
        $this->assertSame(['Certification', $withinArea->name, 'Area', $area->name, null], [$rows[$limited->public_id]['source'], $rows[$limited->public_id]['certification'], $rows[$limited->public_id]['limitedTo'], $rows[$limited->public_id]['area'], $rows[$limited->public_id]['endsOn']], 'Where it gives what it carries is the area it is managed from.');
        $this->assertSame([$roleHolder->public_id], array_keys($this->rowsOf($this->runReport('adminRoles', [], $holdingsBlind), $ours)), 'A reader who does not see every holding is given no certification\'s row.');
        $this->assertSame([], $this->rowsOf($this->runReport('adminRoles', [], $nameless), [$holder, $limited]), 'A holder whose name the caller may not see is in no row.');
    }

    public function test_admin_roles_gives_the_last_use_of_a_certification_after_a_call_it_let_in(): void
    {
        $holder = $this->people->person();
        $this->grantTo($holder, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
        [$reader, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData, Permission::CertificationsCertificationHoldingView]);
        $this->assertNull($this->rowsOf($this->runReport('adminRoles', [], $admin), [$holder])[$holder->public_id]['lastUsed']);
        $this->travel(1)->days();

        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $this->signedInAgain($holder))->assertStatus(200);

        $this->assertSame($this->day(0), $this->rowsOf($this->runReport('adminRoles', [], $this->signedInAgain($reader)), [$holder])[$holder->public_id]['lastUsed']);
    }

    public function test_admin_roles_reads_the_same_statements_for_more_holders_of_a_certification(): void
    {
        $certification = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $more = 20;
        $batch = 200;
        $today = $this->days->today();
        [$counting, $bindings] = $this->app->make(CertificationStandings::class)->countingCondition($today);
        $held = fn (): int => $this->app->make(CertificationHoldings::class)->listQuery(null, null, null, $today, null, $this->app->make(CertificationSources::class)->carriesCondition())->whereRaw($counting, $bindings)->count();
        while ($held() === 0 || intdiv($held(), $batch) !== intdiv($held() + $more, $batch)) {
            $this->grantTo($this->people->person(), $certification);
        }
        $definition = $this->app->make(ReportDefinitions::class)->find('adminRoles');
        $this->assertNotNull($definition);
        $query = new ReportQuery($today, $today, $this->days->now());
        $definition->rows($query, 100_000);
        $few = $this->statementsOf(static fn (): array => $definition->rows($query, 100_000));
        foreach (range(1, $more) as $each) {
            $this->grantTo($this->people->person(), $certification);
        }

        $this->assertSame($few, $this->statementsOf(static fn (): array => $definition->rows($query, 100_000)), 'More holders of a certification take no read of their own.');
    }

    /**
     * A certification of the test's own that carries some permissions, given by hand and renewed by a new
     * grant, its levels and permissions apart set directly, as no operation of this test's sets them.
     *
     * @param  list<Permission>  $permissions  What it carries: each at its level, or apart where it stands apart.
     * @param  ?PermissionsWithin  $within  Where they reach; null for everywhere.
     * @param  ?Area  $area  The area it is managed from; null for none.
     * @param  ?int  $validityDays  How many days a period lasts; null where it never expires.
     */
    private function carrying(array $permissions, ?PermissionsWithin $within = null, ?Area $area = null, ?int $validityDays = null): Certification
    {
        $certification = $this->app->make(Certifications::class)->create(new CertificationFacts('Certification '.$this->ids->next()->value, '', $area, $validityDays, 10, 20, [RenewalMethod::Grant], null, null, true));
        $levels = [];
        $apart = [];
        foreach ($permissions as $permission) {
            $level = $permission->level();
            if ($level === null) {
                $apart[] = $permission;
            } elseif (! ($levels[$permission->area()->value] ?? Level::None)->includes($level)) {
                $levels[$permission->area()->value] = $level;
            }
        }
        DB::transaction(static function () use ($certification, $levels, $apart, $within): void {
            foreach (PermissionArea::cases() as $each) {
                $certification->setAttribute($each->value.'_level', ($levels[$each->value] ?? Level::None)->value);
            }
            $certification->permissions_within = $within?->value;
            $certification->save();
            foreach ($apart as $permission) {
                (new CertificationPermissionApart(['certification_id' => $certification->id, 'permission' => $permission->value]))->save();
            }
        });

        return $certification->refresh();
    }

    /**
     * Give a new person a role and the certification it needs, due for renewal at once, so the holding
     * counts and is due to stop.
     *
     * @param  RoleGrantService  $grants  The list of roles given.
     * @param  Role  $role  A role that needs the certification.
     * @param  Certification  $certification  A certification due for renewal as soon as it is given.
     */
    private function giveDue(RoleGrantService $grants, Role $role, Certification $certification): void
    {
        $holder = $this->people->person();
        $this->assertInstanceOf(RoleGrant::class, $grants->give($holder, $role, null, ActedBy::system()));
        $this->grantTo($holder, $certification);
    }

    /**
     * Give holdings of two roles to new people until each list of holdings, those that count and those
     * stopped, holds at least one and can take some more without needing another batch, so a count of
     * statements compares like with like whatever earlier tests of the run left.
     *
     * @param  Role  $counts  A role that needs nothing.
     * @param  Role  $stops  A role that needs a certification nobody holds.
     * @param  int  $more  How many more each list must take.
     */
    private function roomInOneBatch(Role $counts, Role $stops, int $more): void
    {
        $batch = 200;
        $fits = static fn (int $held): bool => $held > 0 && intdiv($held - 1, $batch) === intdiv($held + $more - 1, $batch);
        $holdings = $this->app->make(RoleHoldings::class);
        $grants = $this->app->make(RoleGrantService::class);
        foreach ([[$counts, static fn (): int => $holdings->current()->count()], [$stops, static fn (): int => $holdings->stopped()->count()]] as [$role, $held]) {
            while (! $fits($held())) {
                $this->assertInstanceOf(RoleGrant::class, $grants->give($this->people->person(), $role, null, ActedBy::system()));
            }
        }
    }

    /**
     * A certification of the test's own that carries nothing, given by hand and renewed by a new grant.
     *
     * @param  ?int  $validityDays  How many days a period lasts; null where it never expires.
     */
    private function certification(?int $validityDays): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationFacts('Certification '.$this->ids->next()->value, '', null, $validityDays, 10, 20, [RenewalMethod::Grant], null, null, true));
    }

    /**
     * A role of the test's own that gives some permissions and needs some certifications, made by nobody.
     *
     * @param  list<Permission>  $permissions  What it gives: each at its level, or apart where it stands apart.
     * @param  list<Certification>  $needs  What it needs.
     */
    private function roleNeeding(array $permissions, array $needs): Role
    {
        $levels = [];
        foreach (PermissionArea::cases() as $part) {
            $levels[$part->value] = Level::None;
        }
        $apart = [];
        foreach ($permissions as $permission) {
            $level = $permission->level();
            if ($level === null) {
                $apart[] = $permission;
            } elseif (! $levels[$permission->area()->value]->includes($level)) {
                $levels[$permission->area()->value] = $level;
            }
        }
        $role = $this->app->make(RoleService::class)->createAs(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($levels), $apart), ActedBy::system(), array_map(static fn (Certification $certification): string => $certification->public_id, $needs));
        $this->assertInstanceOf(Role::class, $role);

        return $role;
    }

    /**
     * Grant a person a certification by hand now, by the system: a first grant, or a renewal.
     *
     * @param  Person  $person  Who.
     * @param  Certification  $certification  What.
     */
    private function grantTo(Person $person, Certification $certification): CertificationHolding
    {
        $holding = DB::transaction(fn (): CertificationHolding|Refusal => $this->app->make(CertificationHoldings::class)->grant(
            $person,
            (new Certification)->newQuery()->whereKey($certification->id)->lockForUpdate()->firstOrFail(),
            GrantMethod::Hand,
            ActedBy::system(),
            null,
        ));
        $this->assertInstanceOf(CertificationHolding::class, $holding);

        return $holding;
    }

    /**
     * The rows of a run about some people, each its cells by column, by the person's id, in the run's order.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @param  list<Person>  $people  The people.
     * @return array<string, array<string, mixed>>
     */
    private function rowsOf(TestResponse $response, array $people): array
    {
        $ids = array_map(static fn (Person $person): string => $person->public_id, $people);
        $rows = [];
        foreach ((array) $response->json('result.rows') as $row) {
            if (in_array($row['personId'], $ids, true)) {
                $rows[(string) $row['personId']] = ApiTestCase::withoutTags(array_column((array) $row['cells'], 'value', 'column'));
            }
        }

        return $rows;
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
     * A day some days from today, `Y-m-d`.
     *
     * @param  int  $days  How many days on; a negative count goes back.
     */
    private function day(int $days): string
    {
        return $this->days->dayOf(CarbonImmutable::now()->addDays($days));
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
}
