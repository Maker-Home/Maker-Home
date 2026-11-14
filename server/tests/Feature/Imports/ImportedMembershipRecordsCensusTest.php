<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Models\Imports\ImportedMembershipRecord;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * What the import keeps of what a source says of each record of a membership passes the audit census
 * (docs/design.md AUD-9, R51): every column and every reference declared, no column the database fills,
 * no foreign key that acts.
 */
final class ImportedMembershipRecordsCensusTest extends TestCase
{
    public function test_the_record_of_what_the_source_says_of_a_membership_declares_every_column_and_reference(): void
    {
        $this->assertContains(ImportedMembershipRecord::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([ImportedMembershipRecord::class]));
        $this->assertContains('imported_membership_records', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['imported_membership_records']));
    }
}
