<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Services\ServiceWaitlistEntry;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The waitlists' record passes the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills and no foreign key that acts; and one entry not ended
 * is held for one person at one service by the database.
 */
final class ServiceWaitlistsCensusTest extends TestCase
{
    public function test_the_entries_declare_every_column_and_reference_and_their_table_neither_fills_nor_acts(): void
    {
        $this->assertContains(ServiceWaitlistEntry::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([ServiceWaitlistEntry::class]));
        $this->assertContains('service_waitlist_entries', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['service_waitlist_entries']));
    }

    public function test_one_entry_not_ended_is_held_for_one_person_at_one_service(): void
    {
        $index = (string) DB::scalar('select indexdef from pg_indexes where indexname = ?', ['service_waitlist_entries_one_per_person']);

        $this->assertStringContainsString('UNIQUE INDEX', $index);
        $this->assertStringContainsString('WHERE (ended_at IS NULL)', $index);
    }
}
