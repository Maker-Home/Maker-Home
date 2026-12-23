<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Enums\WorkingTable;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The channels part's record passes the audit census (AUD-9, R51), and what its runs keep
 * is working state, on the one list of working tables (D154).
 */
final class DirectorySyncsCensusTest extends DirectorySyncsTestCase
{
    public function test_what_its_runs_keep_is_on_the_list_of_working_tables(): void
    {
        $working = array_map(static fn (WorkingTable $table): string => $table->value, WorkingTable::cases());
        foreach (['directory_sync_additions', 'directory_sync_refusals', 'directory_sync_marks'] as $table) {
            $this->assertContains($table, $working);
            $this->assertNotContains($table, AuditedModelCensus::recordTables());
        }
    }
}
