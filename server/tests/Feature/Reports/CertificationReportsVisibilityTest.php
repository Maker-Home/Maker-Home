<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Database\Fixtures\CourseFixture;
use PragmaRX\Google2FA\Google2FA;

/**
 * Who may see what of the certification reports (docs/design.md REP-7, REP-4, CERT-6): each needs the
 * permission that views holdings for every record, so a caller without it, and an area's steward or a
 * course's instructor who holds it for those alone, is refused the run, a saved view and a schedule; the
 * grants name a granter only to a caller who may see their name, the rows that name nobody given to
 * anyone who runs it; an export of the grants needs the permission to export personal data, and one of
 * the holders, which names nobody, does not; a token narrowed to reports alone is refused each, and one
 * that includes certifications runs it; and an integration key that holds the permissions runs each.
 */
final class CertificationReportsVisibilityTest extends CertificationReportsTestCase
{
    /** Each report, with the body of a run of today. */
    private const array REPORTS = [
        'certificationHolders' => [],
        'certificationGrants' => ['period' => true],
        'toolCertifiedMembers' => [],
    ];

    public function test_a_caller_without_the_permission_is_refused_each_report(): void
    {
        [, $reportsAlone] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        foreach (array_keys(self::REPORTS) as $report) {
            $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $this->bodyOf($report), $reportsAlone)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certificationHolding.view', 'certifications.certificationHolding.mine.view');
        }
    }

    public function test_a_steward_of_one_area_and_an_instructor_for_one_course_are_refused_the_run_a_saved_view_and_a_schedule_of_each(): void
    {
        $keeper = $this->keeper();
        $area = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value], $keeper)->assertStatus(201)->json('id');
        $course = $this->app->make(CourseFixture::class)->forMembers()->public_id;
        $this->grant($keeper, $this->people->person(), $this->certification($keeper, ['areaId' => $area]));
        $this->grant($keeper, $this->people->person(), $this->certification($keeper, ['courseId' => $course]));
        $schedulesRole = $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView])->public_id;

        foreach (['steward' => $this->limited(HoldingLimitType::Area, $area), 'instructor' => $this->limited(HoldingLimitType::Course, $course)] as $who => $limited) {
            $this->assertCount(1, (array) $this->callOperation('GET', '/api/v1/certificationHoldings', null, $limited)->assertStatus(200)->json('items'), "The list gives the {$who} their own.");
            foreach (array_keys(self::REPORTS) as $report) {
                $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $this->bodyOf($report), $limited)
                    ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certificationHolding.view', 'certifications.certificationHolding.mine.view');
                $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => $report, 'name' => 'Certifications'], [...$limited, 'Idempotency-Key' => $this->ids->next()->value])
                    ->assertStatus(403)->assertJsonPath('error.permission', 'certifications.certificationHolding.view', 'certifications.certificationHolding.mine.view');
                $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => $report, 'frequency' => 'daily', 'roleId' => $schedulesRole], [...$limited, 'Idempotency-Key' => $this->ids->next()->value])
                    ->assertStatus(403)->assertJsonPath('error.permission', 'certifications.certificationHolding.view', 'certifications.certificationHolding.mine.view');
            }
        }
    }

    public function test_a_token_narrowed_to_reports_alone_is_refused_each_report_and_one_that_includes_certifications_runs_it(): void
    {
        $permissions = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];
        $person = $this->people->withSignIn();
        $factors = $this->app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $factors->setUpAuthenticator($person, 'Phone', $secret, $this->app->make(Google2FA::class)->getCurrentOtp($secret)));
        $this->give($person, $permissions);
        $reportsAlone = $this->callers->withPersonalToken($person, [TokenScope::ReportsChange])['headers'];
        $withCertifications = $this->callers->withPersonalToken($person, [TokenScope::ReportsChange, TokenScope::CertificationsRead, TokenScope::RolePowers])['headers'];

        foreach (array_keys(self::REPORTS) as $report) {
            $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $this->bodyOf($report), $reportsAlone)
                ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
            $this->runReport($report, $this->bodyOf($report), $withCertifications);
        }
    }

    public function test_a_caller_who_may_not_see_a_granters_name_is_given_only_the_rows_that_name_nobody(): void
    {
        $granter = $this->people->person(name: 'Hidden Granter');
        $keeper = $this->keeper($granter);
        $certification = $this->certification($keeper);
        $this->grant($keeper, $this->people->person(), $certification);
        $this->imported($this->people->person(), $certification);
        [, $blind] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::CertificationsCertificationHoldingView]);
        $body = $this->bodyOf('certificationGrants');

        $response = $this->runReport('certificationGrants', $body, $blind);
        $this->assertSame([['import', null]], array_map(static fn (array $row): array => [$row['method'], $row['personId']], $this->rowsOf($response, [$certification])));
        $this->assertStringNotContainsString('Hidden Granter', (string) $response->getContent());
        $this->assertSame(['hand', 'import'], array_column($this->rowsOf($this->runReport('certificationGrants', $body, $this->viewer()), [$certification]), 'method'), 'A caller who sees names is given both.');
    }

    public function test_an_integration_key_that_holds_the_permissions_runs_each_report(): void
    {
        $granter = $this->people->person();
        $keeper = $this->keeper($granter);
        $certification = $this->certification($keeper);
        $this->grant($keeper, $this->people->person(), $certification);
        $key = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);

        $this->assertSame([1], array_column($this->rowsOf($this->runReport('certificationHolders', [], $key), [$certification]), 'current'));
        $this->assertSame([$granter->public_id], array_column($this->rowsOf($this->runReport('certificationGrants', $this->bodyOf('certificationGrants'), $key), [$certification]), 'personId'));
        $this->runReport('toolCertifiedMembers', [], $key);
    }

    /**
     * A person signed in who views the holdings of one area's or one course's certifications alone, sees
     * people's names, and runs reports and makes views and schedules everywhere.
     *
     * @param  HoldingLimitType  $type  The type of record the holding is limited to.
     * @param  string  $recordId  The record.
     * @return array<string, string>
     */
    private function limited(HoldingLimitType $type, string $recordId): array
    {
        [$person, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Certifications ? Level::View : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Limited '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit($type, $recordId)));

        return $headers;
    }

    /**
     * The body of a run of today of a report: a period of today alone for a report of a period.
     *
     * @param  string  $report  The report's key.
     * @return array<string, string>
     */
    private function bodyOf(string $report): array
    {
        return isset(self::REPORTS[$report]['period']) ? ['from' => $this->day(), 'to' => $this->day()] : [];
    }
}
