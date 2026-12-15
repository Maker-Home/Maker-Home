<?php

/*
 * An event, a class or a general event, has one start, one end and the areas it books, its own (docs/design.md
 * EVT-1, EVT-15, EVT-25). A multi-date offering is several events: a run where it recurs, or chained courses.
 *
 * `events.starts_at` and `events.ends_at` are its moments in UTC, the end after the start, filled from the
 * earliest start and the latest end of the rows the times were kept in; an event that had none is given its
 * moment of making and its length, else an hour. `events.length_seconds` goes: an event's length is its end
 * less its start. `event_areas` names the areas it books, in order, each for its part or the whole event,
 * filled from the earliest of those rows. A check-in and a no-show mark are one per registration, a time entry
 * one per instructor of the event, the earliest kept where there were several. A request to move a class
 * keeps the start, the end and the areas asked. A flat fee is for the class, so the arrangements lose what it
 * was paid for and an earning loses that and its count. The two tables the times were kept in are dropped.
 *
 * An event, a check-in, a time entry and a request answer the new fields, so the answers kept for a repeat of
 * the calls that make them are forgotten. No column has a default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The operations whose kept answers carry an event, a check-in, a time entry or a request. */
    private const array KEPT_ANSWERS = ['createEvent', 'repeatEvent', 'scheduleClass', 'requestEventChangeRequest', 'checkInRegistration', 'startClass', 'endClass', 'correctTimeEntry'];

    /**
     * Give each event its start, its end and its areas, and drop the tables they were kept in.
     */
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->timestampTz('starts_at', 6)->nullable();
            $table->timestampTz('ends_at', 6)->nullable();
        });
        DB::statement('UPDATE events SET starts_at = held.starts_at, ends_at = held.ends_at
            FROM (SELECT event_id, MIN(starts_at) AS starts_at, MAX(ends_at) AS ends_at FROM event_meetings GROUP BY event_id) AS held
            WHERE held.event_id = events.id');
        DB::statement('UPDATE events SET starts_at = events.created_at,
                ends_at = events.created_at + make_interval(secs => COALESCE(events.length_seconds, (SELECT courses.length_seconds FROM courses WHERE courses.id = events.course_id), 3600))
            WHERE events.starts_at IS NULL');
        DB::statement('ALTER TABLE events ALTER COLUMN starts_at SET NOT NULL');
        DB::statement('ALTER TABLE events ALTER COLUMN ends_at SET NOT NULL');
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_end_after_start CHECK (ends_at > starts_at)');
        Schema::table('events', function (Blueprint $table): void {
            $table->index('starts_at');
        });
        DB::statement('ALTER TABLE events DROP CONSTRAINT events_seats_of_a_general_event_alone');
        DB::statement('ALTER TABLE events DROP CONSTRAINT events_length_in_bounds');
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn('length_seconds');
        });
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_seats_of_a_general_event_alone CHECK (course_id IS NULL OR recorded_at IS NOT NULL OR seat_limit IS NULL)');

        Schema::create('event_areas', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_id')->constrained('events');
            $table->foreignId('area_id')->constrained('areas');
            $table->integer('position');
            $table->timestampTz('starts_at', 6)->nullable();
            $table->timestampTz('ends_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->unique(['event_id', 'position']);
            $table->index('area_id');
        });
        DB::statement('ALTER TABLE event_areas ADD CONSTRAINT event_areas_position_from_one CHECK (position >= 1)');
        DB::statement('ALTER TABLE event_areas ADD CONSTRAINT event_areas_part_whole CHECK ((starts_at IS NULL AND ends_at IS NULL) OR (starts_at IS NOT NULL AND ends_at IS NOT NULL AND starts_at < ends_at))');
        DB::statement('INSERT INTO event_areas (public_id, event_id, area_id, position, starts_at, ends_at, created_at, updated_at)
            SELECT held.public_id, first.event_id, held.area_id, held.position, held.starts_at, held.ends_at, held.created_at, held.updated_at
            FROM event_meeting_areas AS held
            JOIN (SELECT DISTINCT ON (event_id) id, event_id FROM event_meetings ORDER BY event_id, starts_at, id) AS first ON first.id = held.event_meeting_id');

        foreach (['event_check_ins', 'event_no_shows'] as $table) {
            DB::statement("DELETE FROM {$table} WHERE id NOT IN (
                SELECT DISTINCT ON (kept.event_registration_id) kept.id FROM {$table} AS kept
                JOIN event_meetings ON event_meetings.id = kept.event_meeting_id
                ORDER BY kept.event_registration_id, event_meetings.starts_at, kept.id)");
            Schema::table($table, function (Blueprint $table): void {
                $table->dropColumn('event_meeting_id');
                $table->unique('event_registration_id');
            });
        }

        Schema::table('event_time_entries', function (Blueprint $table): void {
            $table->bigInteger('event_id')->nullable();
        });
        DB::statement('UPDATE event_time_entries SET event_id = event_meetings.event_id FROM event_meetings WHERE event_meetings.id = event_time_entries.meeting_id');
        DB::statement('DELETE FROM event_time_entries WHERE id NOT IN (
            SELECT DISTINCT ON (kept.event_id, kept.person_id) kept.id FROM event_time_entries AS kept
            JOIN event_meetings ON event_meetings.id = kept.meeting_id
            ORDER BY kept.event_id, kept.person_id, event_meetings.starts_at, kept.id)');
        DB::statement('ALTER TABLE event_time_entries ALTER COLUMN event_id SET NOT NULL');
        Schema::table('event_time_entries', function (Blueprint $table): void {
            $table->dropColumn('meeting_id');
            $table->foreign('event_id')->references('id')->on('events');
            $table->unique(['event_id', 'person_id']);
        });

        Schema::table('event_change_requests', function (Blueprint $table): void {
            $table->timestampTz('starts_at', 6)->nullable();
            $table->timestampTz('ends_at', 6)->nullable();
            $table->jsonb('areas')->nullable();
        });
        DB::statement("UPDATE event_change_requests SET
                starts_at = (SELECT MIN((asked->>'startsAt')::timestamptz) FROM jsonb_array_elements(meetings) AS asked),
                ends_at = (SELECT MAX((asked->>'endsAt')::timestamptz) FROM jsonb_array_elements(meetings) AS asked),
                areas = COALESCE((SELECT asked->'areas' FROM jsonb_array_elements(meetings) AS asked ORDER BY (asked->>'startsAt')::timestamptz LIMIT 1), '[]'::jsonb)
            WHERE meetings IS NOT NULL");
        DB::statement("DELETE FROM event_change_requests WHERE type = 'move' AND (starts_at IS NULL OR ends_at IS NULL OR ends_at <= starts_at)");
        DB::statement('ALTER TABLE event_change_requests DROP CONSTRAINT event_change_requests_what_is_asked');
        Schema::table('event_change_requests', function (Blueprint $table): void {
            $table->dropColumn('meetings');
        });
        DB::statement("ALTER TABLE event_change_requests ADD CONSTRAINT event_change_requests_what_is_asked CHECK ((type = 'cancel' AND starts_at IS NULL AND ends_at IS NULL AND areas IS NULL) OR (type = 'move' AND starts_at IS NOT NULL AND ends_at IS NOT NULL AND areas IS NOT NULL AND ends_at > starts_at))");

        foreach (['course_pay_arrangements', 'event_pay_arrangements', 'event_submitted_pay_arrangements'] as $table) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_per_for_flat");
        }
        DB::statement('ALTER TABLE event_submitted_pay_arrangements DROP CONSTRAINT event_submitted_pay_arrangements_none_set_is_bare');
        foreach (['course_pay_arrangements', 'event_pay_arrangements', 'event_submitted_pay_arrangements'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->dropColumn('per');
            });
        }
        DB::statement('ALTER TABLE event_submitted_pay_arrangements ADD CONSTRAINT event_submitted_pay_arrangements_none_set_is_bare CHECK (type IS NOT NULL OR (amount IS NULL AND hours IS NULL AND percent IS NULL AND materials_fee_counts IS NULL AND NOT from_course))');

        DB::statement('ALTER TABLE person_earnings DROP CONSTRAINT person_earnings_facts_with_working_out');
        Schema::table('person_earnings', function (Blueprint $table): void {
            $table->dropColumn(['meetings', 'terms_per']);
        });
        DB::statement('ALTER TABLE person_earnings ADD CONSTRAINT person_earnings_facts_with_working_out CHECK (worked_out = (terms_type IS NOT NULL AND scheduled_seconds IS NOT NULL AND taught_seconds IS NOT NULL AND head_count IS NOT NULL AND fees_collected IS NOT NULL AND share_percent IS NOT NULL) AND (worked_out OR (terms_amount IS NULL AND terms_hours IS NULL AND terms_percent IS NULL AND terms_materials_fee_counts IS NULL)))');

        Schema::drop('event_meeting_areas');
        Schema::drop('event_meetings');

        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
