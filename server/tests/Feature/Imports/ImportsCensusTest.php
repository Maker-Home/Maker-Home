<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Models\Imports\ImportComparisonRow;
use App\Models\Imports\ImportLink;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportUnplacedRecord;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The imports part's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts.
 */
final class ImportsCensusTest extends TestCase
{
    /** The part's record tables. */
    private const array TABLES = ['import_runs', 'import_links', 'import_unplaced_records', 'import_comparison_rows'];

    public function test_every_imports_model_declares_every_column_and_reference(): void
    {
        $models = [ImportRun::class, ImportLink::class, ImportUnplacedRecord::class, ImportComparisonRow::class];

        foreach ($models as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings($models));
    }

    public function test_no_imports_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }
}
