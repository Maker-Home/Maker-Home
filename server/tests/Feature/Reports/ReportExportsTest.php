<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ExportPath;
use App\Models\Reports\Export;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Support\Facades\DB;

/**
 * The one export path (docs/design.md REP-7, AUD-2, ADM-1): a run downloaded as a file, every export
 * recorded with who, what, how many rows and to whom.
 */
final class ReportExportsTest extends ReportsTestCase
{
    public function test_a_personal_export_without_the_permission_is_refused_and_one_with_it_is_recorded_with_its_row_count(): void
    {
        $this->storage();
        $person = $this->people->person(name: '=Formula Person');
        [, $admin] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList]);
        [, $exporter] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList, Permission::ReportsPersonalDataExport]);
        $refusedRun = (string) $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $admin)->assertStatus(202)->json('id');
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $exporter)->assertStatus(202)->json('id');
        $before = $this->stored(Export::class)->whereIn('path', [ExportPath::Download->value, ExportPath::PersonalDownload->value])->count();

        $this->callOperation('POST', '/api/v1/reportRuns/'.$refusedRun.'/exports', null, $admin)->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
        $this->callOperation('POST', '/api/v1/reportRuns/'.$refusedRun.'/personalExports', null, $admin)->assertStatus(403)->assertJsonPath('error.permission', 'reports.personalData.export');
        $this->assertSame($before, $this->stored(Export::class)->whereIn('path', [ExportPath::Download->value, ExportPath::PersonalDownload->value])->count());

        $file = $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/personalExports', null, $exporter)->assertStatus(200);
        $this->assertStringContainsString('no-store', (string) $file->headers->get('Cache-Control'));
        $this->assertStringContainsString('attachment', (string) $file->headers->get('Content-Disposition'));
        $csv = (string) $file->streamedContent();
        $this->assertStringStartsWith('Name,"Date of birth",Standing,"On file since"', $csv);
        $this->assertStringContainsString("'=Formula Person", $csv, 'A cell a spreadsheet would run is written with a quote before it.');

        $export = $this->stored(Export::class)->where('report_run', $runId)->where('path', ExportPath::PersonalDownload->value)->firstOrFail();
        $this->assertSame(ExportPath::PersonalDownload, $export->path);
        $this->assertSame(substr_count(trim($csv), "\n"), $export->row_count);
        $this->assertGreaterThan(0, $export->people_count);
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $export->public_id)->where('action', 'exported')->count());
        $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/personalExports', null, $admin)->assertStatus(403);
        $this->assertSame(1, $this->stored(Export::class)->where('report_run', $runId)->where('path', ExportPath::PersonalDownload->value)->count(), 'Another caller exports nothing of a run that is not theirs.');
        unset($person);
    }

    public function test_another_callers_run_is_not_found_to_export(): void
    {
        $this->storage();
        [, $owner] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList, Permission::ReportsPersonalDataExport]);
        [, $other] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList, Permission::ReportsPersonalDataExport]);
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $owner)->assertStatus(202)->json('id');

        $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/personalExports', null, $other)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exports', null, $other)->assertStatus(404);
    }

    public function test_a_report_that_holds_no_personal_data_is_exported_with_its_totals_and_recorded(): void
    {
        $this->storage();
        [, $caller] = $this->signedIn([Permission::ReportsReportRun]);
        $personal = $this->sample(static fn (ReportQuery $query): array => [], Permission::MoneyAccountView);
        $plain = $this->sample(static fn (ReportQuery $query): array => [
            new ReportRowValues(null, ['group' => 'a', 'count' => 2]),
            new ReportRowValues(null, ['group' => 'b', 'count' => 3]),
        ], Permission::MoneyAccountView, personal: false);
        $personalRun = (string) $this->callOperation('POST', '/api/v1/reports/'.$personal->key().'/runs', [], $caller)->assertStatus(202)->json('id');
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/'.$plain->key().'/runs', [], $caller)->assertStatus(202)->json('id');

        $this->callOperation('POST', '/api/v1/reportRuns/'.$personalRun.'/exports', null, $caller)->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
        $csv = (string) $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exports', null, $caller)->assertStatus(200)->streamedContent();

        $this->assertSame("Name,Group,Count,\"Date of birth\"\n,a,2,\n,b,3,\nTotal,,5,\n", $csv);
        $export = $this->stored(Export::class)->where('report_run', $runId)->firstOrFail();
        $this->assertSame([ExportPath::Download, 2, 0], [$export->path, $export->row_count, $export->people_count]);
        $this->assertSame(0, $this->stored(Export::class)->where('report_run', $personalRun)->where('path', ExportPath::Download->value)->count(), 'A refused download records nothing.');
    }
}
