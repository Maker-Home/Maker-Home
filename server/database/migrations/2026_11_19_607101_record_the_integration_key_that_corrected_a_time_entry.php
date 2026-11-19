<?php

/*
 * The integration key that corrected an instructor's times at a meeting (docs/design.md INS-2, API-22): a
 * key given the permission to correct time entries corrects one, and the entry records the key as who
 * corrected it. The table gains `corrected_by_integration_key_id`, the key, null for a correction a person
 * made, or none. A check holds that at most one of the two is set. `event_time_entries_correction_whole` is
 * made again: a corrected entry names exactly one who corrected it, with its reason, and one not corrected
 * names neither. Every row on file keeps its person and names no key. No foreign key acts (R51). Safe to
 * run again.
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
        if (! Schema::hasColumn('event_time_entries', 'corrected_by_integration_key_id')) {
            Schema::table('event_time_entries', function (Blueprint $table): void {
                $table->foreignId('corrected_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('corrected_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE event_time_entries DROP CONSTRAINT IF EXISTS event_time_entries_one_corrected_by');
        DB::statement('ALTER TABLE event_time_entries ADD CONSTRAINT event_time_entries_one_corrected_by CHECK (corrected_by_person_id IS NULL OR corrected_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE event_time_entries DROP CONSTRAINT IF EXISTS event_time_entries_correction_whole');
        DB::statement('ALTER TABLE event_time_entries ADD CONSTRAINT event_time_entries_correction_whole CHECK ((correction_reason IS NULL) = (corrected_at IS NULL) AND (corrected_at IS NULL) = (corrected_by_person_id IS NULL AND corrected_by_integration_key_id IS NULL))');
    }
};
