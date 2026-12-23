<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\WorkingTable;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The imports part's records pass the audit census (AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts. A run and its two lists
 * are working state (R88), on the list of working tables and so not records.
 */
final class ImportsCensusTest extends TestCase
{
    public function test_runs_and_their_lists_are_working_tables(): void
    {
        $working = array_map(static fn (WorkingTable $table): string => $table->value, WorkingTable::cases());
        foreach (['import_runs', 'import_unplaced_records', 'import_comparison_rows'] as $table) {
            $this->assertContains($table, $working);
            $this->assertNotContains($table, AuditedModelCensus::recordTables());
        }
    }
}
