<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;

/**
 * Who may see what of the agreement reports (docs/design.md AGR-9, REP-7, SEC-10, PRM-15): each is refused
 * without the permission to run reports and without its own; who is current, the signatures and who runs
 * out give a person who reads their own agreements their own row alone, and a guardian their own and their
 * child's; a standing is shown, and filtered on, only to a caller who sees every person's account; a past
 * day of who is current and of who runs out is refused to a caller who does not see the admin class of
 * everyone; the filter on who is current is refused to a caller who does not see every person's name; an export of each needs the permission to export personal data; and an integration key that
 * holds the permissions runs each as a person would.
 */
final class AgreementReportsVisibilityTest extends AgreementReportsTestCase
{
    /** Each report of the package, with the body of a run of today. */
    private const array REPORTS = [
        'agreementStatus' => [],
        'agreementSignatures' => ['period' => true],
        'agreementSignaturesExpiring' => [],
        'agreementsUnsignedForEvents' => [],
    ];

    /** Each report's own permission. */
    private const array PERMISSIONS = [
        'agreementStatus' => 'members.agreementSignature.view', 'members.agreementSignature.mine.view',
        'agreementSignatures' => 'members.agreementSignature.view', 'members.agreementSignature.mine.view',
        'agreementSignaturesExpiring' => 'members.agreementSignature.view', 'members.agreementSignature.mine.view',
        'agreementsUnsignedForEvents' => 'events.registration.viewAll',
    ];

    public function test_each_report_is_refused_without_the_permission_to_run_reports_and_without_its_own(): void
    {
        [, $noReports] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $keyWithout = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);
        [, $personWithout] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        foreach (array_keys(self::REPORTS) as $report) {
            $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $this->bodyOf($report), $noReports)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'reports.report.run');
            $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $this->bodyOf($report), $keyWithout)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', self::PERMISSIONS[$report]);
        }
        $this->callOperation('POST', '/api/v1/reports/agreementsUnsignedForEvents/runs', [], $personWithout)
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
        [, $asGuardian] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView], person: $guardian);
        [, $asMember] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView], person: $member);
        $parameters = ['documentId' => $agreement->public_id];

        foreach (['agreementStatus' => ['parameters' => $parameters], 'agreementSignatures' => ['from' => $this->day(-31), 'to' => $this->day(), 'parameters' => $parameters], 'agreementSignaturesExpiring' => ['parameters' => $parameters]] as $report => $body) {
            $this->assertSame(self::idsOf([$guardian, $minor]), $this->peopleOf($this->runReport($report, $body, $asGuardian)), "{$report} gives a guardian their own rows and their child's.");
            $this->assertSame([$member->public_id], $this->peopleOf($this->runReport($report, $body, $asMember)), "{$report} gives a member their own row alone.");
        }
    }

    public function test_a_standing_is_shown_and_filtered_on_only_for_a_caller_who_sees_every_persons_account(): void
    {
        $agreement = $this->agreement(40);
        $person = $this->people->person();
        $this->signed($agreement, $person, at: $this->daysAgo(30));
        $blind = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);
        $seeing = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::ReportsReportRunExportPersonalData]);
        $parameters = ['documentId' => $agreement->public_id];

        foreach (['agreementStatus', 'agreementSignaturesExpiring'] as $report) {
            $this->assertSame([null], array_column($this->rowsOf($this->runReport($report, ['parameters' => $parameters], $blind), [$person]), 'standing'), "{$report} leaves the standing empty.");
            $this->assertSame(['none'], array_column($this->rowsOf($this->runReport($report, ['parameters' => $parameters], $seeing), [$person]), 'standing'));
            $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', ['parameters' => [...$parameters, 'standing' => 'none']], $blind)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.membership.view');
            $this->runReport($report, ['parameters' => [...$parameters, 'standing' => 'none']], $seeing);
        }
    }

    public function test_a_past_day_of_who_is_current_and_of_who_runs_out_is_refused_to_a_caller_who_does_not_see_the_admin_class_of_everyone(): void
    {
        $without = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersAgreementSignatureView, Permission::ReportsReportRunExportPersonalData]);
        $with = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);

        foreach (['agreementStatus', 'agreementSignaturesExpiring'] as $report) {
            $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', ['on' => $this->day(-1)], $without)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.person.view');
            $this->runReport($report, [], $without);
            $this->runReport($report, ['on' => $this->day(-1)], $with);
        }
    }

    public function test_the_current_filter_is_refused_to_a_caller_who_does_not_see_everyones_name(): void
    {
        $without = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersAgreementSignatureView, Permission::ReportsReportRunExportPersonalData]);
        $with = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);

        $refused = $this->callOperation('POST', '/api/v1/reports/agreementStatus/runs', ['parameters' => ['current' => 'false']], $without)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.person.view');
        $this->assertNull($refused->json('result'), 'No rows are given, filtered or not.');
        $this->runReport('agreementStatus', ['parameters' => ['current' => 'false']], $with);
    }

    public function test_an_integration_key_that_holds_the_permissions_runs_each_report(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->signed($agreement, $person);
        $key = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersAgreementSignatureView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::ReportsReportRunExportPersonalData]);
        $parameters = ['documentId' => $agreement->public_id];

        foreach (array_keys(self::REPORTS) as $report) {
            $this->runReport($report, $this->bodyOf($report), $key);
        }
        $this->assertSame([[$person->public_id, true]], array_map(static fn (array $row): array => [$row['personId'], $row['current']], $this->rowsOf($this->runReport('agreementStatus', ['parameters' => $parameters], $key), [$person])));
        $this->assertCount(1, $this->rowsOf($this->runReport('agreementSignatures', [...$this->bodyOf('agreementSignatures'), 'parameters' => $parameters], $key), [$person]));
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
