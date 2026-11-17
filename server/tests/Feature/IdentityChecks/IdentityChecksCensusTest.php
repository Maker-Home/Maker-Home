<?php

declare(strict_types=1);

namespace Tests\Feature\IdentityChecks;

use App\Models\IdentityChecks\IdentityCheck;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The identity checks part's table obeys the audit path (docs/design.md AUD-1, AUD-9, R51, D154): the
 * check model declares every column's audit class and its references, and its table has no default and
 * no foreign key that acts.
 */
final class IdentityChecksCensusTest extends IdentityChecksTestCase
{
    public function test_the_check_model_declares_every_column_and_reference(): void
    {
        $this->assertContains(IdentityCheck::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([IdentityCheck::class]));
    }

    public function test_the_checks_table_has_no_default_and_no_foreign_key_that_acts(): void
    {
        $this->assertContains('identity_checks', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['identity_checks']));
    }
}
