<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\WorkingTable;
use App\Models\Imports\ImportLink;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The imports part's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts. A run and its two lists
 * are working state (R88), on the list of working tables and so not records.
 */
final class ImportsCensusTest extends TestCase
{
    /** The part's record tables. */
    private const array TABLES = ['import_links'];

    public function test_every_imports_model_declares_every_column_and_reference(): void
    {
        $this->assertContains(ImportLink::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([ImportLink::class]));
    }

    public function test_no_imports_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_runs_and_their_lists_are_working_tables(): void
    {
        $working = array_map(static fn (WorkingTable $table): string => $table->value, WorkingTable::cases());
        foreach (['import_runs', 'import_unplaced_records', 'import_comparison_rows'] as $table) {
            $this->assertContains($table, $working);
            $this->assertNotContains($table, AuditedModelCensus::recordTables());
        }
    }
}
