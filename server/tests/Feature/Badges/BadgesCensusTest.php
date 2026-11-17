<?php

declare(strict_types=1);

namespace Tests\Feature\Badges;

use App\Enums\WorkingTable;
use App\Models\Badges\BadgeEnrollment;
use App\Support\Audit\RecordWriteRefused;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The badges part's tables obey the audit path (docs/design.md AUD-1, AUD-9, R51, D154): the enrollment
 * model declares every column's audit class and its reference, its table has no default and no foreign
 * key that acts, and the uses of an enrollment are working state, on the list and no record table.
 */
final class BadgesCensusTest extends BadgesTestCase
{
    public function test_the_enrollment_model_declares_every_column_and_reference(): void
    {
        $this->assertContains(BadgeEnrollment::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([BadgeEnrollment::class]));
    }

    public function test_the_enrollments_table_has_no_default_and_no_foreign_key_that_acts(): void
    {
        $this->assertContains('badge_enrollments', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['badge_enrollments']));
    }

    public function test_the_uses_of_an_enrollment_are_working_state_written_through_the_store(): void
    {
        $this->assertSame(WorkingTable::BadgeEnrollmentUses, WorkingTable::tryFrom('badge_enrollment_uses'));
        $this->assertNotContains('badge_enrollment_uses', AuditedModelCensus::recordTables());
        $this->expectException(RecordWriteRefused::class);
        DB::table('badge_enrollment_uses')->where('badge_enrollment_id', 0)->update(['last_used_at' => now()]);
    }
}
