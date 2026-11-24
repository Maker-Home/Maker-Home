<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ExportPath;
use App\Models\Reports\Export;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * The one export path (docs/design.md REP-3, REP-7, AUD-2): a run of a report given as a file downloaded
 * as one, every export recorded with who, what, how many rows and to whom. A test's own report is given
 * as a file, as the voting roll and the accounting export are; the list of people is not.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ReportExportsTest extends ReportsTestCase
{
    #[Group('slow')]
    public function test_a_file_without_the_permission_is_refused_and_one_with_it_is_recorded_with_its_row_count(): void
    {
        $this->storage();
        $person = $this->people->person(name: '=Formula Person');
        $sample = $this->sample(static fn (ReportQuery $query): array => [new ReportRowValues($person->publicId(), ['name' => $person->display_name, 'group' => 'a', 'count' => 1])]);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [, $exporter] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::ReportsReportRunExportPersonalData]);
        $refusedRun = (string) $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $admin)->assertStatus(202)->json('id');
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $exporter)->assertStatus(202)->json('id');
        $before = $this->stored(Export::class)->where('path', ExportPath::PersonalDownload->value)->count();

        $this->callOperation('POST', '/api/v1/reportRuns/'.$refusedRun.'/exportPersonalData', null, $admin)->assertStatus(403)->assertJsonPath('error.permission', 'reports.reportRun.exportPersonalData');
        $this->assertSame($before, $this->stored(Export::class)->where('path', ExportPath::PersonalDownload->value)->count());

        $file = $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exportPersonalData', null, $exporter)->assertStatus(200);
        $this->assertStringContainsString('no-store', (string) $file->headers->get('Cache-Control'));
        $this->assertStringContainsString('attachment', (string) $file->headers->get('Content-Disposition'));
        $csv = (string) $file->streamedContent();
        $this->assertStringStartsWith('Name,Group,Count,"Date of birth"', $csv);
        $this->assertStringContainsString("'=Formula Person", $csv, 'A cell a spreadsheet would run is written with a quote before it.');

        $export = $this->stored(Export::class)->where('report_run', $runId)->where('path', ExportPath::PersonalDownload->value)->firstOrFail();
        $this->assertSame(ExportPath::PersonalDownload, $export->path);
        $this->assertSame(1, $export->row_count);
        $this->assertGreaterThan(0, $export->people_count);
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $export->public_id)->where('action', 'exported')->count());
        $announced = array_values(array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0] === HookName::ReportExported && ($hook[1]['exportId'] ?? null) === $export->public_id));
        $this->assertCount(1, $announced, 'Each export recorded is announced, with ids and counts alone.');
        $this->assertSame([ExportPath::PersonalDownload->value, true, $export->row_count, $export->people_count], [$announced[0][1]['path'], $announced[0][1]['personalDownload'], $announced[0][1]['rowCount'], $announced[0][1]['peopleCount']]);
        $this->assertStringNotContainsString('Formula Person', (string) json_encode($announced[0][1]), 'Nothing of what the rows held is announced.');
        $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exportPersonalData', null, $admin)->assertStatus(403);
        $this->assertSame(1, $this->stored(Export::class)->where('report_run', $runId)->where('path', ExportPath::PersonalDownload->value)->count(), 'Another caller exports nothing of a run that is not theirs.');
    }

    public function test_a_report_not_given_as_a_file_is_not_found_to_export_and_records_nothing(): void
    {
        $this->storage();
        [, $exporter] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::ReportsReportRunExportPersonalData]);
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $exporter)->assertStatus(202)->json('id');
        $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $exporter)->assertStatus(200);
        $this->assertFalse($this->callOperation('GET', '/api/v1/reports/peopleList', null, $exporter)->assertStatus(200)->json('downloadable'));
        $this->assertTrue($this->callOperation('GET', '/api/v1/reports/votingRoll', null, $exporter)->assertStatus(200)->json('downloadable'));

        $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exportPersonalData', null, $exporter)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame(0, $this->stored(Export::class)->where('report_run', $runId)->whereIn('path', [ExportPath::Download->value, ExportPath::PersonalDownload->value])->count(), 'The list of people is read by its run, and no file of it leaves.');
    }

    #[Group('slow')]
    public function test_another_callers_run_is_not_found_to_export(): void
    {
        $this->storage();
        [, $owner] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::ReportsReportRunExportPersonalData]);
        [, $other] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::ReportsReportRunExportPersonalData]);
        $sample = $this->sample(static fn (ReportQuery $query): array => []);
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $owner)->assertStatus(202)->json('id');

        $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exportPersonalData', null, $other)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_file_is_written_with_its_totals_and_recorded(): void
    {
        $this->storage();
        [, $caller] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData]);
        $plain = $this->sample(static fn (ReportQuery $query): array => [
            new ReportRowValues(null, ['group' => 'a', 'count' => 2]),
            new ReportRowValues(null, ['group' => 'b', 'count' => 3]),
        ], Permission::MoneyAccountView, personal: false);
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/'.$plain->key().'/runs', [], $caller)->assertStatus(202)->json('id');

        $csv = (string) $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exportPersonalData', null, $caller)->assertStatus(200)->streamedContent();

        $this->assertSame("Name,Group,Count,\"Date of birth\"\n,a,2,\n,b,3,\nTotal,,5,\n", $csv);
        $export = $this->stored(Export::class)->where('report_run', $runId)->firstOrFail();
        $this->assertSame([ExportPath::PersonalDownload, 2, 0], [$export->path, $export->row_count, $export->people_count]);
    }

    public function test_a_cell_is_escaped_by_its_value_whatever_its_column_declares(): void
    {
        $this->storage();
        [, $caller] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData]);
        $plain = $this->sample(static fn (ReportQuery $query): array => [
            new ReportRowValues(null, ['group' => '+plus', 'count' => '=1+1']),
            new ReportRowValues(null, ['group' => '-minus', 'count' => 4]),
            new ReportRowValues(null, ['group' => '@at', 'count' => '@SUM(A1)']),
            new ReportRowValues(null, ['group' => "\ttab", 'count' => "\rreturn"]),
        ], Permission::MoneyAccountView, personal: false);
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/'.$plain->key().'/runs', [], $caller)->assertStatus(202)->json('id');

        $csv = (string) $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exportPersonalData', null, $caller)->assertStatus(200)->streamedContent();

        foreach (["'+plus", "'=1+1", "'-minus", "'@at", "'@SUM(A1)", "'\ttab", "'\rreturn"] as $escaped) {
            $this->assertStringContainsString($escaped, $csv, 'A text a spreadsheet would read as a formula is written with a quote before it, in a column of whole numbers too.');
        }
        $this->assertStringContainsString(',4,', $csv, 'A whole number is written as it is.');
    }

    public function test_a_row_that_asks_a_permission_is_left_out_of_the_rows_the_totals_and_the_file_of_a_reader_without_it(): void
    {
        $this->storage();
        $plain = $this->sample(static fn (ReportQuery $query): array => [
            new ReportRowValues(null, ['group' => 'a', 'count' => 2]),
            new ReportRowValues(null, ['group' => 'b', 'count' => 3, 'amount' => new Money(300, 'USD')], shownWith: Permission::MoneyPaymentView),
        ], Permission::MoneyAccountView, personal: false, moneyTotals: static fn (ReportQuery $query): array => ['amount' => [new Money(300, 'USD')]]);
        [, $without] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData]);
        [, $with] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::ReportsReportRunExportPersonalData]);
        $read = [];
        $csv = [];
        foreach (['without' => $without, 'with' => $with] as $who => $as) {
            $runId = (string) $this->callOperation('POST', '/api/v1/reports/'.$plain->key().'/runs', [], $as)->assertStatus(202)->json('id');
            $read[$who] = $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $as)->assertStatus(200);
            $csv[$who] = (string) $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exportPersonalData', null, $as)->assertStatus(200)->streamedContent();
        }

        $this->assertCount(1, (array) $read['without']->json('result.rows'));
        $this->assertSame("Name,Group,Count,\"Date of birth\",Amount\n,a,2,,\nTotal,,2,,\n", $csv['without'], 'The row, its count and its amount are in no part of the file.');
        $this->assertCount(2, (array) $read['with']->json('result.rows'));
        $this->assertSame("Name,Group,Count,\"Date of birth\",Amount\n,a,2,,\n,b,3,,\"300 USD\"\nTotal,,5,,\n", $csv['with']);
        $this->assertSame([1, 2], [$read['without']->json('result.rowCount'), $read['with']->json('result.rowCount')]);
        $this->assertNotContains('amount', array_column((array) $read['without']->json('result.totals'), 'column'), 'The amount total over the row is given only with it.');
        $this->assertContains('amount', array_column((array) $read['with']->json('result.totals'), 'column'));
    }

    public function test_a_money_cell_is_written_with_its_currency_and_the_total_line_adds_up_counts_alone(): void
    {
        $this->storage();
        [, $caller] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData]);
        $plain = $this->sample(static fn (ReportQuery $query): array => [
            new ReportRowValues(null, ['group' => 'a', 'count' => 1, 'amount' => new Money(1250, 'USD')]),
            new ReportRowValues(null, ['group' => '=b', 'count' => 2, 'amount' => new Money(300, 'EUR')]),
        ], Permission::MoneyAccountView, personal: false, moneyTotals: static fn (ReportQuery $query): array => ['amount' => [new Money(1250, 'USD'), new Money(300, 'EUR')]]);
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/'.$plain->key().'/runs', [], $caller)->assertStatus(202)->json('id');

        $csv = (string) $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exportPersonalData', null, $caller)->assertStatus(200)->streamedContent();

        $this->assertSame("Name,Group,Count,\"Date of birth\",Amount\n,a,1,,\"1250 USD\"\n,'=b,2,,\"300 EUR\"\nTotal,,3,,\n", $csv, 'An amount is written in minor units with its currency, a text that would run is escaped, and the total line adds up counts alone.');
    }
}
