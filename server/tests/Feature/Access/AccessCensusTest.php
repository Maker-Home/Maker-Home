<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Models\Access\AccessRecord;
use App\Models\Access\ToolSession;
use App\Support\Audit\AuditPathViolation;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The access part's record and its tool sessions pass the audit census (docs/design.md AUD-9, R51, ACC-9), and a record of a check
 * is kept as it was written (ACC-13): never changed and never removed, but for a merge moving the person
 * it names, which another test of the part proves.
 */
final class AccessCensusTest extends AccessTestCase
{
    public function test_the_record_declares_every_column_and_reference(): void
    {
        $this->assertContains(AccessRecord::class, AuditedModelCensus::applicationModels());
        $this->assertContains(ToolSession::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([AccessRecord::class, ToolSession::class]));
    }

    public function test_the_records_table_has_no_default_and_no_foreign_key_that_acts(): void
    {
        $this->assertContains('access_records', AuditedModelCensus::recordTables());
        $this->assertContains('tool_sessions', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['access_records', 'tool_sessions', 'tools']));
    }

    public function test_a_record_is_never_changed_or_removed(): void
    {
        $this->check($this->codeOf($this->states->lapsed()), $this->reader())->assertStatus(200)->assertJsonPath('allowed', false);
        $record = $this->stored(AccessRecord::class)->whereKey($this->lastRecord())->firstOrFail();

        $record->setAttribute('allowed', true);
        $this->assertThrows(static fn (): bool => DB::transaction(static fn (): bool => $record->save()), AuditPathViolation::class);
        $this->assertThrows(static fn (): ?bool => DB::transaction(static fn (): ?bool => $record->delete()), AuditPathViolation::class);

        $this->assertFalse($this->stored(AccessRecord::class)->whereKey($record->id)->value('allowed'));
    }
}
