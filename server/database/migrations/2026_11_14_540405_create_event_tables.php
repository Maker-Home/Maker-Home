<?php

/*
 * The events part's records (docs/design.md EVT-1, EVT-2, EVT-5, EVT-6, EVT-8, EVT-12, EVT-15, EVT-25,
 * EVT-26, EVT-28, EVT-29, AGE-4, AGR-4).
 *
 * An event (`events`) is its title and description as plain text, the course it teaches or none, who it is
 * for, its place (a room, online with its link, or elsewhere in a line of words, or none yet for a draft),
 * how a person comes, its seat limit or none, its three prices (each an amount and a currency, or none), the
 * length a meeting of it lasts by default, whether it asks the waiver, the moments it was published, last
 * moved after publishing and canceled with the two reasons, and the first event of its run where it is a
 * repeat. No status, no count of seats and no day is kept: each is worked out when asked (P6). A meeting
 * (`event_meetings`) is a start and an end, moments in UTC, kept under its own id when its time moves. An
 * age line (`event_age_lines`) is a line for one age band, named by the age the band starts at. A tie to a
 * category (`event_category_links`) is one row for each category an event names.
 *
 * The course, the room and the category are named by their rows' keys. Their foreign keys are added by the
 * migration that joins this part to the parts that hold them.
 *
 * Like every record table, none has a default but its key and public id, and their references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the four tables.
     */
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('title');
            $table->text('description');
            $table->bigInteger('course_id')->nullable();
            $table->text('audience');
            $table->text('place_kind')->nullable();
            $table->bigInteger('room_id')->nullable();
            $table->text('online_link')->nullable();
            $table->text('place_words')->nullable();
            $table->text('registration');
            $table->integer('seat_limit')->nullable();
            $table->bigInteger('member_price_amount')->nullable();
            $table->text('member_price_currency')->nullable();
            $table->bigInteger('nonmember_price_amount')->nullable();
            $table->text('nonmember_price_currency')->nullable();
            $table->bigInteger('materials_fee_amount')->nullable();
            $table->text('materials_fee_currency')->nullable();
            $table->integer('length_seconds')->nullable();
            $table->boolean('waiver_asked');
            $table->timestampTz('published_at', 6)->nullable();
            $table->timestampTz('moved_at', 6)->nullable();
            $table->text('move_reason')->nullable();
            $table->timestampTz('canceled_at', 6)->nullable();
            $table->text('cancel_reason')->nullable();
            $table->foreignId('first_of_run_event_id')->nullable()->constrained('events');
            $table->timestampsTz(6);

            $table->index('course_id');
            $table->index('room_id');
            $table->index('first_of_run_event_id');
        });
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_audience_known CHECK (audience IN ('everyone', 'members', 'private'))");
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_registration_known CHECK (registration IN ('here', 'none', 'elsewhere'))");
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_place_whole CHECK ((place_kind IS NULL AND room_id IS NULL AND online_link IS NULL AND place_words IS NULL) OR (place_kind = 'room' AND room_id IS NOT NULL AND online_link IS NULL AND place_words IS NULL) OR (place_kind = 'online' AND room_id IS NULL AND online_link IS NOT NULL AND place_words IS NULL) OR (place_kind = 'elsewhere' AND room_id IS NULL AND online_link IS NULL AND place_words IS NOT NULL))");
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_seat_limit_in_bounds CHECK (seat_limit IS NULL OR seat_limit >= 1)');
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_length_in_bounds CHECK (length_seconds IS NULL OR length_seconds >= 60)');
        foreach (['member_price', 'nonmember_price', 'materials_fee'] as $price) {
            DB::statement("ALTER TABLE events ADD CONSTRAINT events_{$price}_whole CHECK (({$price}_amount IS NULL) = ({$price}_currency IS NULL) AND ({$price}_amount IS NULL OR {$price}_amount >= 0))");
        }
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_move_has_its_reason CHECK ((moved_at IS NULL) = (move_reason IS NULL))');
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_canceling_has_its_reason CHECK ((canceled_at IS NULL) = (cancel_reason IS NULL))');
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_private_never_published CHECK (audience <> 'private' OR published_at IS NULL)");

        Schema::create('event_meetings', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_id')->constrained('events');
            $table->timestampTz('starts_at', 6);
            $table->timestampTz('ends_at', 6);
            $table->timestampsTz(6);

            $table->index(['event_id', 'starts_at']);
            $table->index('starts_at');
        });
        DB::statement('ALTER TABLE event_meetings ADD CONSTRAINT event_meetings_end_after_start CHECK (ends_at > starts_at)');

        Schema::create('event_age_lines', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_id')->constrained('events');
            $table->integer('from_age');
            $table->text('line');
            $table->timestampsTz(6);

            $table->unique(['event_id', 'from_age']);
        });
        DB::statement("ALTER TABLE event_age_lines ADD CONSTRAINT event_age_lines_line_known CHECK (line IN ('alone', 'withGuardian', 'notAtAll') AND from_age >= 0)");

        Schema::create('event_category_links', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_id')->constrained('events');
            $table->bigInteger('event_category_id');
            $table->timestampsTz(6);

            $table->unique(['event_id', 'event_category_id']);
            $table->index('event_category_id');
        });
    }
};
