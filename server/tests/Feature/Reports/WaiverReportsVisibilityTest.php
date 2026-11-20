<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;

/**
 * Who may see what of the waiver reports (docs/design.md AGR-9, REP-7, SEC-10, PRM-15): each is refused
 * without the permission to run reports and without its own; who is current, the signatures and who runs
 * out give a person who reads their own agreements their own row alone, and a guardian their own and their
 * child's; a standing is shown, and filtered on, only to a caller who sees every person's account; a past
 * day of who is current and of who runs out is refused to a caller who does not see the admin class of
 * everyone; the filter on who is current is refused to a caller who does not see every person's name; an export of each needs the permission to export personal data; and an integration key that
 * holds the permissions runs each as a person would.
 */
final class WaiverReportsVisibilityTest extends WaiverReportsTestCase
{
    /** Each report of the package, with the body of a run of today. */
    private const array REPORTS = [
        'waiverStatus' => [],
        'waiverSignatures' => ['period' => true],
        'waiversRunningOut' => [],
        'waiverUnsignedForEvents' => [],
    ];

    /** Each report's own permission. */
    private const array PERMISSIONS = [
        'waiverStatus' => 'members.agreement.view',
        'waiverSignatures' => 'members.agreement.view',
        'waiversRunningOut' => 'members.agreement.view',
        'waiverUnsignedForEvents' => 'events.registration.viewAll',
    ];

    public function test_each_report_is_refused_without_the_permission_to_run_reports_and_without_its_own(): void
    {
        [, $noReports] = $this->signedIn([Permission::MembersAgreementView, Permission::EventsRegistrationViewAll, Permission::MembersPersonView]);
        $keyWithout = $this->key([Permission::ReportsReportRun, Permission::MembersPersonView, Permission::ReportsPersonalDataExport]);
        [, $personWithout] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonView]);

        foreach (array_keys(self::REPORTS) as $report) {
            $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $this->bodyOf($report), $noReports)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'reports.report.run');
            $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $this->bodyOf($report), $keyWithout)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', self::PERMISSIONS[$report]);
        }
        $this->callOperation('POST', '/api/v1/reports/waiverUnsignedForEvents/runs', [], $personWithout)
            ->assertStatus(403)->assertJsonPath('error.permission', 'events.registration.viewAll');
    }

    public function test_a_caller_who_reads_their_own_agreements_is_given_their_own_row_and_a_guardian_their_childs_too(): void
    {
        $agreement = $this->agreement(40);
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $member = $this->people->person();
        $other = $this->people->person();
        foreach ([[$guardian, null], [$minor, null], [$minor, $guardian], [$member, null], [$other, null]] as [$person, $by]) {
            $this->signed($agreement, $person, $by, $this->daysAgo(30));
        }
        [, $asGuardian] = $this->signedIn([Permission::ReportsReportRun], person: $guardian);
        [, $asMember] = $this->signedIn([Permission::ReportsReportRun], person: $member);
        $parameters = ['documentId' => $agreement->public_id];

        foreach (['waiverStatus' => ['parameters' => $parameters], 'waiverSignatures' => ['from' => $this->day(-31), 'to' => $this->day(), 'parameters' => $parameters], 'waiversRunningOut' => ['parameters' => $parameters]] as $report => $body) {
            $this->assertSame(self::idsOf([$guardian, $minor]), $this->peopleOf($this->runReport($report, $body, $asGuardian)), "{$report} gives a guardian their own rows and their child's.");
            $this->assertSame([$member->public_id], $this->peopleOf($this->runReport($report, $body, $asMember)), "{$report} gives a member their own row alone.");
        }
    }

    public function test_a_standing_is_shown_and_filtered_on_only_for_a_caller_who_sees_every_persons_account(): void
    {
        $agreement = $this->agreement(40);
        $person = $this->people->person();
        $this->signed($agreement, $person, at: $this->daysAgo(30));
        $blind = $this->key([Permission::ReportsReportRun, Permission::MembersAgreementView, Permission::MembersPersonView, Permission::ReportsPersonalDataExport]);
        $seeing = $this->key([Permission::ReportsReportRun, Permission::MembersAgreementView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::ReportsPersonalDataExport]);
        $parameters = ['documentId' => $agreement->public_id];

        foreach (['waiverStatus', 'waiversRunningOut'] as $report) {
            $this->assertSame([null], array_column($this->rowsOf($this->runReport($report, ['parameters' => $parameters], $blind), [$person]), 'standing'), "{$report} leaves the standing empty.");
            $this->assertSame(['none'], array_column($this->rowsOf($this->runReport($report, ['parameters' => $parameters], $seeing), [$person]), 'standing'));
            $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', ['parameters' => [...$parameters, 'standing' => 'none']], $blind)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.membership.view');
            $this->runReport($report, ['parameters' => [...$parameters, 'standing' => 'none']], $seeing);
        }
    }

    public function test_a_past_day_of_who_is_current_and_of_who_runs_out_is_refused_to_a_caller_who_does_not_see_the_admin_class_of_everyone(): void
    {
        $without = $this->key([Permission::ReportsReportRun, Permission::MembersAgreementView, Permission::ReportsPersonalDataExport]);
        $with = $this->key([Permission::ReportsReportRun, Permission::MembersAgreementView, Permission::MembersPersonView, Permission::ReportsPersonalDataExport]);

        foreach (['waiverStatus', 'waiversRunningOut'] as $report) {
            $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', ['on' => $this->day(-1)], $without)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.person.view');
            $this->runReport($report, [], $without);
            $this->runReport($report, ['on' => $this->day(-1)], $with);
        }
    }

    public function test_the_current_filter_is_refused_to_a_caller_who_does_not_see_everyones_name(): void
    {
        $without = $this->key([Permission::ReportsReportRun, Permission::MembersAgreementView, Permission::ReportsPersonalDataExport]);
        $with = $this->key([Permission::ReportsReportRun, Permission::MembersAgreementView, Permission::MembersPersonView, Permission::ReportsPersonalDataExport]);

        $refused = $this->callOperation('POST', '/api/v1/reports/waiverStatus/runs', ['parameters' => ['current' => 'false']], $without)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.person.view');
        $this->assertNull($refused->json('result'), 'No rows are given, filtered or not.');
        $this->runReport('waiverStatus', ['parameters' => ['current' => 'false']], $with);
    }

    public function test_an_export_of_each_report_needs_the_permission_to_export_personal_data(): void
    {
        [, $caller] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersAgreementView, Permission::EventsRegistrationViewAll, Permission::MembersPersonView]);

        foreach (array_keys(self::REPORTS) as $report) {
            $runId = (string) $this->runReport($report, $this->bodyOf($report), $caller)->json('id');
            $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exports', null, $caller)->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
            $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/personalExports', null, $caller)->assertStatus(403)->assertJsonPath('error.permission', 'reports.personalData.export');
        }
    }

    public function test_an_integration_key_that_holds_the_permissions_runs_each_report(): void
    {
        $agreement = $this->agreement();
        $this->asWaiver($agreement);
        $person = $this->people->person();
        $this->signed($agreement, $person);
        $key = $this->key([Permission::ReportsReportRun, Permission::MembersAgreementView, Permission::EventsRegistrationViewAll, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::ReportsPersonalDataExport]);

        foreach (array_keys(self::REPORTS) as $report) {
            $this->runReport($report, $this->bodyOf($report), $key);
        }
        $this->assertSame([[$person->public_id, true]], array_map(static fn (array $row): array => [$row['personId'], $row['current']], $this->rowsOf($this->runReport('waiverStatus', [], $key), [$person])));
        $this->assertCount(1, $this->rowsOf($this->runReport('waiverSignatures', $this->bodyOf('waiverSignatures'), $key), [$person]));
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
