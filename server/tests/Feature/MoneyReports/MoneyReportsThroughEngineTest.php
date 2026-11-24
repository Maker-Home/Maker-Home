<?php

declare(strict_types=1);

namespace Tests\Feature\MoneyReports;

use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ExportPath;
use App\Models\Reports\Export;
use App\Services\Memberships\MembershipDays;
use App\Support\System\SystemSettings;
use Database\Fixtures\LedgerFixture;
use Tests\Feature\Reports\ReportsTestCase;

/**
 * A money report as the engine runs and exports it (docs/design.md REP-1, REP-3, PAY-15): the accounting
 * file is refused to a caller without its permission, and a caller who has it but is not given a payer
 * is given none of that payer's rows, no totals over them, and exports none of them.
 */
final class MoneyReportsThroughEngineTest extends ReportsTestCase
{
    public function test_the_accounting_file_is_refused_without_its_permission_and_keeps_a_payer_from_a_caller_not_given_them(): void
    {
        $this->storage();
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, 'USD');
        $rows = $this->app->make(LedgerFixture::class);
        $payer = $this->people->person(name: 'Ledger Payer');
        $rows->pay($rows->invoice($payer, [2500]), 3000);
        $today = $this->app->make(MembershipDays::class)->today();
        $period = ['from' => $today, 'to' => $today];

        [, $without] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView]);
        $this->callOperation('POST', '/api/v1/reports/accountingExport/runs', $period, $without)
            ->assertStatus(403)->assertJsonPath('error.permission', Permission::MoneyAccountingExportView->value);

        [, $sees] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData, Permission::MoneyAccountingExportView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        $given = $this->callOperation('POST', '/api/v1/reports/accountingExport/runs', $period, $sees)->assertStatus(202);
        $this->assertAnswersAsDeclared($given);
        $this->assertCount(2, array_filter((array) $given->json('result.rows'), static fn (array $row): bool => $row['personId'] === $payer->public_id), 'The fee and the credit the payment left.');

        [, $blind] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData, Permission::MoneyAccountingExportView]);
        $refused = $this->callOperation('POST', '/api/v1/reports/accountingExport/runs', $period, $blind)->assertStatus(202);
        $this->assertAnswersAsDeclared($refused);
        $this->assertNotContains($payer->public_id, array_column((array) $refused->json('result.rows'), 'personId'));
        $this->assertSame([], array_values(array_filter((array) $refused->json('result.totals'), static fn (array $total): bool => $total['column'] === 'amount')), 'A total over a row the caller is not given is withheld.');
        $this->assertStringNotContainsString($payer->display_name, (string) $refused->getContent());

        $runId = (string) $refused->json('id');
        $csv = (string) $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exportPersonalData', null, $blind)->assertStatus(200)->streamedContent();
        $this->assertStringNotContainsString($payer->display_name, $csv);
        $this->assertStringNotContainsString($payer->public_id, $csv);
        $this->assertSame(1, $this->stored(Export::class)->where('report_run', $runId)->where('path', ExportPath::PersonalDownload->value)->count(), 'The export is recorded.');
    }
}
