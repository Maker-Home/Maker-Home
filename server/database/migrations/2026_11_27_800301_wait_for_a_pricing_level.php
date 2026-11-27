<?php

/*
 * event_waitlist_entries.pricing_level_id (docs/design.md EVT-31, EVT-43): the pricing level a place waits
 * for, where its event limits its seats by numbers on its levels, which then has a waiting list for each
 * level with a number and none of its own; null for a place on the one list of an event limited by its own
 * number. No foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Name the level a place waits for.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE event_waitlist_entries ADD COLUMN pricing_level_id bigint NULL REFERENCES pricing_levels (id)');
        DB::statement('CREATE INDEX event_waitlist_entries_pricing_level_id_index ON event_waitlist_entries (pricing_level_id)');
    }
};
