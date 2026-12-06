<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Models\Reports\Export;
use App\Models\Reports\ReportSchedule;
use App\Models\Reports\SavedView;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The reports part's records pass the audit census (docs/design.md AUD-9, R51), and the kept runs are a
 * working table.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs: `mh
 * test phpunit integration --group slow`.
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
}
