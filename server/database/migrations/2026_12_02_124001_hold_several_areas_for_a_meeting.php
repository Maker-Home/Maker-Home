<?php

/*
 * An event held in more than one area (docs/design.md EVT-25): each meeting names its areas, in the order
 * named, each held for the whole meeting or for a part of it, `event_meeting_areas`, a record. A part is a
 * start and an end, both or neither. An area may be named on one meeting more than once. The event's own
 * area goes: a place of type `area` carries no fact of its own, and its areas are its meetings'. A request
 * to move a class names its meetings whole, each with its areas, so its own area goes too. No column has a
 * default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of a meeting's areas, and drop the event's and the request's one area.
     */
    public function up(): void
    {
        Schema::create('event_meeting_areas', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_meeting_id')->constrained('event_meetings');
            $table->foreignId('area_id')->constrained('areas');
            $table->integer('position');
            $table->timestampTz('starts_at', 6)->nullable();
            $table->timestampTz('ends_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->unique(['event_meeting_id', 'position']);
            $table->index('area_id');
        });
        DB::statement('ALTER TABLE event_meeting_areas ADD CONSTRAINT event_meeting_areas_position_from_one CHECK (position >= 1)');
        DB::statement('ALTER TABLE event_meeting_areas ADD CONSTRAINT event_meeting_areas_part_whole CHECK ((starts_at IS NULL AND ends_at IS NULL) OR (starts_at IS NOT NULL AND ends_at IS NOT NULL AND starts_at < ends_at))');

        DB::statement('ALTER TABLE events DROP CONSTRAINT events_place_whole');
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn('area_id');
        });
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_place_whole CHECK ((place_type IS NULL AND online_link IS NULL AND place_words IS NULL) OR (place_type = 'area' AND online_link IS NULL AND place_words IS NULL) OR (place_type = 'online' AND online_link IS NOT NULL AND place_words IS NULL) OR (place_type = 'elsewhere' AND online_link IS NULL AND place_words IS NOT NULL))");

        DB::statement('ALTER TABLE event_change_requests DROP CONSTRAINT event_change_requests_what_is_asked');
        Schema::table('event_change_requests', function (Blueprint $table): void {
            $table->dropColumn('area_id');
        });
        DB::statement("ALTER TABLE event_change_requests ADD CONSTRAINT event_change_requests_what_is_asked CHECK ((type = 'cancel' AND meetings IS NULL) OR (type = 'move' AND meetings IS NOT NULL))");
    }
};
