<?php

/*
 * The integration key that ended an entry on an item's waitlist (docs/design.md SVC-2, API-22): a key's
 * assignment of an item to a person holding an offer ends their entry as accepted, and the entry records the
 * key as who ended it. The table gains `ended_by_integration_key_id`, null for an entry a person ended, one
 * the system ended, and one still open. A check holds that at most one of the two is set; neither means the
 * system. Every row on file keeps its person and names no key. No foreign key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, and hold that they fit together.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('item_waitlist_entries', 'ended_by_integration_key_id')) {
            Schema::table('item_waitlist_entries', function (Blueprint $table): void {
                $table->foreignId('ended_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('ended_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE item_waitlist_entries DROP CONSTRAINT IF EXISTS item_waitlist_entries_one_ended_by');
        DB::statement('ALTER TABLE item_waitlist_entries ADD CONSTRAINT item_waitlist_entries_one_ended_by CHECK (ended_by_person_id IS NULL OR ended_by_integration_key_id IS NULL)');
    }
};
