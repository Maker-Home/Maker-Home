<?php

/*
 * When each instructor really started and stopped each meeting of a class (docs/design.md INS-1, INS-2,
 * POR-12): `event_time_entries`, a record, one row for a meeting and a person, made at the first press of
 * Start class, at the submitting of attendance or at the first correction, and never before. A time that
 * is null is not recorded, and the scheduled time of the meeting then stands. A correction keeps its
 * reason, when it was made and who made it, all three or none. A stop is after its start where both are
 * recorded. Who taught a meeting and its scheduled times are not stored here: they are the class's
 * instructors and the meeting's own times. No column has a default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of time entries.
     */
    public function up(): void
    {
        Schema::create('event_time_entries', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('meeting_id')->constrained('event_meetings');
            $table->foreignId('person_id')->constrained('people');
            $table->timestampTz('started_at', 6)->nullable();
            $table->timestampTz('stopped_at', 6)->nullable();
            $table->text('correction_reason')->nullable();
            $table->timestampTz('corrected_at', 6)->nullable();
            $table->foreignId('corrected_by_person_id')->nullable()->constrained('people');
            $table->timestampsTz(6);

            $table->unique(['meeting_id', 'person_id']);
            $table->index('person_id');
            $table->index('corrected_by_person_id');
        });
        DB::statement('ALTER TABLE event_time_entries ADD CONSTRAINT event_time_entries_stop_after_start CHECK (started_at IS NULL OR stopped_at IS NULL OR stopped_at > started_at)');
        DB::statement('ALTER TABLE event_time_entries ADD CONSTRAINT event_time_entries_correction_whole CHECK ((correction_reason IS NULL) = (corrected_at IS NULL) AND (corrected_at IS NULL) = (corrected_by_person_id IS NULL))');
    }
};
