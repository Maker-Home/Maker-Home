<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportRuns;
use App\Support\Reports\ReportQuery;
use PHPUnit\Framework\Attributes\Group;

/**
 * What a run tells beside its cells (docs/design.md SEC-10, API-5, REP-7): a parameter that filters on a
 * person's field, a run for a day before today that tells the day each person came on file, and a row
 * that tells a fact by being there. Each is tested with a key that holds one permission less than the
 * answer needs, so that neither the rows, their count nor a total tells what the caller may not see.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ReportVisibilityTest extends ReportsTestCase
{
    #[Group('slow')]
    public function test_a_run_kept_to_one_standing_is_refused_to_a_key_that_does_not_see_standing_for_everyone(): void
    {
        $lapsed = $this->fixture->lapsed();
        $without = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);
        $with = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::ReportsReportRunExportPersonalData]);

        foreach (['peopleList', 'membershipList'] as $report) {
            $refused = $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', ['parameters' => ['standing' => 'lapsed']], $without)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.membership.view');
            $this->assertStringNotContainsString($this->holderOf($lapsed)->public_id, (string) $refused->getContent());
        }
        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $without)->assertStatus(202);

        $given = $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['parameters' => ['standing' => 'lapsed']], $with)->assertStatus(202);
        $this->assertContains($this->holderOf($lapsed)->public_id, array_column((array) $given->json('result.rows'), 'personId'));
        $this->assertSame([VisibilityClass::Account->value], [$this->callOperation('GET', '/api/v1/reports/peopleList', null, $with)->json('parameters.0.filters')]);
    }

    #[Group('slow')]
    public function test_a_kept_run_with_such_a_parameter_is_refused_when_read(): void
    {
        $this->storage();
        $without = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);
        $keyKey = (int) $this->stored(IntegrationKey::class)->latest('id')->value('id');
        $definition = $this->app->make(ReportDefinitions::class)->find('peopleList');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $today = $days->today();
        $runs = $this->app->make(ReportRuns::class);
        // A run kept for the key as though it had been allowed then, as one asked before a permission was taken away is.
        $run = $runs->begin('peopleList', null, $keyKey, new ReportQuery($today, $today, $days->now(), ['standing' => 'lapsed']), false, null);
        $this->assertNotNull($run);
        $done = $this->app->make(ReportEngine::class)->work($definition, $run);

        $this->callOperation('GET', '/api/v1/reportRuns/'.$done->publicId->value, null, $without)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.membership.view')->assertJsonMissingPath('result');

        $plain = $runs->begin('peopleList', null, $keyKey, new ReportQuery($today, $today, $days->now(), []), false, null);
        $this->assertNotNull($plain);
        $this->app->make(ReportEngine::class)->work($definition, $plain);
        $this->callOperation('GET', '/api/v1/reportRuns/'.$plain->publicId->value, null, $without)->assertStatus(200);
    }

    #[Group('slow')]
    public function test_the_people_list_for_a_day_before_today_asks_the_admin_class_which_every_admin_who_may_list_people_sees(): void
    {
        $this->people->person();
        $yesterday = now()->subDay()->format('Y-m-d');
        [, $lister] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);

        $this->assertSame(VisibilityClass::Admin->value, $this->callOperation('GET', '/api/v1/reports/peopleList', null, $lister)->json('pastDayClass'));
        $this->assertSame(Permission::MembersPersonView, VisibilityClass::Admin->seenWith());
        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $lister)->assertStatus(202);
        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['on' => $yesterday], $lister)->assertStatus(202);
    }

    public function test_a_membership_row_is_given_only_to_a_caller_who_sees_its_holders_account(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $holder = $this->holderOf($membership);
        $without = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);
        $with = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersReferralView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::ReportsReportRunExportPersonalData]);

        $refused = $this->callOperation('POST', '/api/v1/reports/membershipList/runs', [], $without)->assertStatus(202);
        $this->assertAnswersAsDeclared($refused);
        $this->assertSame([[], 0, []], [$refused->json('result.rows'), $refused->json('result.rowCount'), $refused->json('result.totals')]);
        $this->assertStringNotContainsString($holder->display_name, (string) $refused->getContent());
        $this->assertStringNotContainsString($holder->public_id, (string) $refused->getContent());

        $given = $this->callOperation('POST', '/api/v1/reports/membershipList/runs', [], $with)->assertStatus(202);
        $this->assertAnswersAsDeclared($given);
        $rows = array_values(array_filter((array) $given->json('result.rows'), static fn (array $row): bool => $row['personId'] === $holder->public_id));
        $this->assertCount(1, $rows);
        $cells = array_column($rows[0]['cells'], 'value', 'column');
        $this->assertSame([$holder->display_name, 'good'], [$cells['holder'], $cells['standing']]);
        $this->assertSame(VisibilityClass::Account->value, $this->callOperation('GET', '/api/v1/reports/membershipList', null, $with)->json('rowClass'));
    }

    public function test_the_memberships_list_keeps_to_one_standing(): void
    {
        $good = $this->fixture->inGoodStanding();
        $lapsed = $this->fixture->lapsed();
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView]);

        $response = $this->callOperation('POST', '/api/v1/reports/membershipList/runs', ['parameters' => ['standing' => 'lapsed']], $admin)->assertStatus(202);
        $this->assertAnswersAsDeclared($response);
        $holders = array_column((array) $response->json('result.rows'), 'personId');
        $this->assertContains($this->holderOf($lapsed)->public_id, $holders);
        $this->assertNotContains($this->holderOf($good)->public_id, $holders);
        foreach ((array) $response->json('result.rows') as $row) {
            $this->assertSame('lapsed', array_column($row['cells'], 'value', 'column')['standing']);
        }
    }

    /**
     * The person who holds a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): Person
    {
        return $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail();
    }
}
