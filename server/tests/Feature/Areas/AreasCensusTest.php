<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use Tests\Support\Audit\AuditedModelCensus;

/** The tools and areas part's records pass the audit path's census (AUD-1). */
final class AreasCensusTest extends AreasTestCase
{
    public function test_the_tables_have_no_default_and_no_foreign_key_that_acts(): void
    {
        foreach (['tools', 'areas', 'tool_age_lines', 'area_age_lines'] as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(['tools', 'areas', 'tool_age_lines', 'area_age_lines', 'hardware', 'access_records']));
    }
}
