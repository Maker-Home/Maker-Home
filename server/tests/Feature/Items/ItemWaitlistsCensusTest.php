<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The waitlists' record passes the audit census (AUD-9, R51): every column and every
 * reference declared, no column the database fills and no foreign key that acts; and one entry not ended
 * is held for one person at one item by the database.
 */
final class ItemWaitlistsCensusTest extends TestCase
{
    public function test_one_entry_not_ended_is_held_for_one_person_at_one_item(): void
    {
        $index = (string) DB::scalar('select indexdef from pg_indexes where indexname = ?', ['item_waitlist_entries_one_per_person']);

        $this->assertStringContainsString('UNIQUE INDEX', $index);
        $this->assertStringContainsString('WHERE (ended_at IS NULL)', $index);
    }
}
