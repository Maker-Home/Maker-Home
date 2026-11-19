<?php

/*
 * The integration key that ended a place on an event's waitlist (docs/design.md EVT-31, API-22): a key that
 * registers a person for an event takes the place they held waiting, and the place records the key.
 * `event_waitlist_entries` gains `ended_by_integration_key_id`, beside `ended_by_person_id`, which may
 * already be null. A place the system ends sets neither column. At most one of the two is set. Every row on
 * file keeps its person and names no key. No foreign key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, and hold that at most one is set.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('event_waitlist_entries', 'ended_by_integration_key_id')) {
            Schema::table('event_waitlist_entries', function (Blueprint $table): void {
                $table->foreignId('ended_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('ended_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE event_waitlist_entries DROP CONSTRAINT IF EXISTS event_waitlist_entries_one_ended_by');
        DB::statement('ALTER TABLE event_waitlist_entries ADD CONSTRAINT event_waitlist_entries_one_ended_by CHECK (ended_by_person_id IS NULL OR ended_by_integration_key_id IS NULL)');
    }
};
