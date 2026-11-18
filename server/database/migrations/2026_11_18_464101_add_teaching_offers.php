<?php

/*
 * Offers to teach (docs/design.md EVT-18): `teaching_offers`, a record, and
 * `teacher_needed_announcements`, a working table.
 *
 * An offer names its instructor and its course and, for an offer to teach a class that is coming with no
 * instructor, that class. An offer for a course holds the starts the instructor can teach, one to five,
 * each a moment in UTC with a comma between, and no class until an admin accepts it, when it names the
 * draft class made of it. An offer for a class holds no starts. It keeps a note, and ends once, as
 * accepted, declined or withdrawn: when, by whom and an admin's reason. Whether it is open is worked out
 * from how it ended. One open offer is held for one instructor and one course, and one for one instructor
 * and one class, by the database. No column has a default and no foreign key acts (R51).
 *
 * A claim of `teacher_needed_announcements` names a course or a class that was announced as needing a
 * teacher, when, and when the events role was warned of a class still without one close to its start, so
 * the job that announces it tells of each once while the fact lasts. A claim is removed once the fact has
 * ended, so a fact that begins again is announced again. Whether a teacher is needed is never read from
 * here (P6).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of offers and the table of claims.
     */
    public function up(): void
    {
        Schema::create('teaching_offers', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('course_id')->constrained('courses');
            $table->foreignId('event_id')->nullable()->constrained('events');
            $table->text('starts');
            $table->text('note')->nullable();
            $table->timestampTz('ended_at', 6)->nullable();
            $table->text('ended_as')->nullable();
            $table->foreignId('ended_by_person_id')->nullable()->constrained('people');
            $table->text('end_reason')->nullable();
            $table->timestampsTz(6);

            $table->index('person_id');
            $table->index('course_id');
            $table->index('event_id');
        });
        DB::statement("ALTER TABLE teaching_offers ADD CONSTRAINT teaching_offers_course_or_class CHECK (starts <> '' OR event_id IS NOT NULL)");
        DB::statement("ALTER TABLE teaching_offers ADD CONSTRAINT teaching_offers_ended_as_known CHECK ((ended_at IS NULL AND ended_as IS NULL) OR (ended_at IS NOT NULL AND ended_as IN ('accepted', 'declined', 'withdrawn')))");
        DB::statement('CREATE UNIQUE INDEX teaching_offers_one_open_per_course ON teaching_offers (person_id, course_id) WHERE ended_at IS NULL AND event_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX teaching_offers_one_open_per_class ON teaching_offers (person_id, event_id) WHERE ended_at IS NULL AND event_id IS NOT NULL');

        Schema::create('teacher_needed_announcements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->nullable()->unique()->constrained('courses');
            $table->foreignId('event_id')->nullable()->unique()->constrained('events');
            $table->timestampTz('announced_at', 6);
            $table->timestampTz('warned_at', 6)->nullable();
        });
        DB::statement('ALTER TABLE teacher_needed_announcements ADD CONSTRAINT teacher_needed_announcements_course_or_class CHECK ((course_id IS NULL) <> (event_id IS NULL))');
    }
};
