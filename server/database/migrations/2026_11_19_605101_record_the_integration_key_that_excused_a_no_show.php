<?php

/*
 * The integration key that excused a no-show (docs/design.md EVT-21, API-22): a key given the permission to
 * decide blocks excuses a registration that is a no-show, and the registration records the key as who
 * excused it. The table gains `no_show_excused_by_integration_key_id`, the key, null for an excuse a person
 * made, or none, its foreign key named here since the name Laravel gives it is too long. A check holds that
 * at most one of the two is set. `event_registrations_no_show_excused_whole` is made again: an excused no-
 * show names exactly one who excused it, with its reason, and one not excused names neither. Every row on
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
     * Add the key's column beside the person's, and hold that they fit together.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('event_registrations', 'no_show_excused_by_integration_key_id')) {
            Schema::table('event_registrations', function (Blueprint $table): void {
                $table->foreignId('no_show_excused_by_integration_key_id')->nullable()->constrained('integration_keys', 'id', 'event_registrations_no_show_excuser_key_foreign');
                $table->index('no_show_excused_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE event_registrations DROP CONSTRAINT IF EXISTS event_registrations_one_no_show_excused_by');
        DB::statement('ALTER TABLE event_registrations ADD CONSTRAINT event_registrations_one_no_show_excused_by CHECK (no_show_excused_by_person_id IS NULL OR no_show_excused_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE event_registrations DROP CONSTRAINT IF EXISTS event_registrations_no_show_excused_whole');
        DB::statement('ALTER TABLE event_registrations ADD CONSTRAINT event_registrations_no_show_excused_whole CHECK ((no_show_excused_at IS NULL) = (no_show_excused_by_person_id IS NULL AND no_show_excused_by_integration_key_id IS NULL) AND (no_show_excused_at IS NULL) = (no_show_excuse_reason IS NULL))');
    }
};
