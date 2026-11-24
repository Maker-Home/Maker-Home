<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Reports\Export;
use App\Models\Reports\ReportSchedule;
use App\Models\Reports\SavedView;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The reports part's records pass the audit census (docs/design.md AUD-9, R51), the kept runs are a
 * working table, and a merge moves every reference the part holds to the person kept (MEM-14).
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ReportsCensusTest extends ReportsTestCase
{
    /** The part's records. */
    private const array MODELS = [SavedView::class, ReportSchedule::class, Export::class];

    /** The part's record tables. */
    private const array TABLES = ['saved_views', 'report_schedules', 'exports'];

    public function test_every_reports_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_reports_table_has_a_default_or_a_foreign_key_that_acts_and_runs_are_working_state(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertNotContains('report_runs', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    #[Group('slow')]
    public function test_a_merge_moves_a_persons_views_and_runs_to_the_person_kept(): void
    {
        [$merged, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Mine'], [...$headers, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201);
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $headers)->assertStatus(202)->json('id');
        $kept = $this->people->person();

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $merged));

        $this->assertSame(1, $this->stored(SavedView::class)->where('person_id', $kept->id)->where('name', 'Mine')->count());
        $this->assertSame(0, $this->stored(SavedView::class)->where('person_id', $merged->id)->count());
        $this->assertSame($kept->id, (int) DB::table('report_runs')->where('public_id', $runId)->value('person_id'));
    }
}
