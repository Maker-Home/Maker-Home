<?php

/*
 * Class requests (docs/design.md EVT-17): each ask of a person's for a course to be scheduled, or
 * suggestion of a class that does not exist yet, `class_requests`, a record. A request names its person,
 * and its course or, for a suggestion, the name and description the person typed; an admin may later put a
 * suggestion under a course, which keeps the words. It keeps the days of the week and the times of day
 * that suit the person, each a list of fixed words with a comma between, empty for any. It ends once, as
 * scheduled, withdrawn or closed: when, by whom, an admin's reason, and the class whose publishing ended
 * it. Whether it is open is worked out from how it ended. One open request is held for one person and one
 * course, by the database. No column has a default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of class requests.
     */
    public function up(): void
    {
        Schema::create('class_requests', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('course_id')->nullable()->constrained('courses');
            $table->text('suggested_name')->nullable();
            $table->text('suggested_description')->nullable();
            $table->text('weekdays');
            $table->text('times_of_day');
            $table->timestampTz('ended_at', 6)->nullable();
            $table->text('ended_as')->nullable();
            $table->foreignId('ended_by_person_id')->nullable()->constrained('people');
            $table->text('end_reason')->nullable();
            $table->foreignId('event_id')->nullable()->constrained('events');
            $table->timestampsTz(6);

            $table->index('person_id');
            $table->index('course_id');
            $table->index('event_id');
        });
        $days = '(monday|tuesday|wednesday|thursday|friday|saturday|sunday)';
        $times = '(morning|afternoon|evening)';
        DB::statement('ALTER TABLE class_requests ADD CONSTRAINT class_requests_course_or_suggestion CHECK (course_id IS NOT NULL OR suggested_name IS NOT NULL)');
        DB::statement('ALTER TABLE class_requests ADD CONSTRAINT class_requests_suggestion_whole CHECK ((suggested_name IS NULL) = (suggested_description IS NULL))');
        DB::statement("ALTER TABLE class_requests ADD CONSTRAINT class_requests_weekdays_known CHECK (weekdays = '' OR weekdays ~ '^{$days}(,{$days})*\$')");
        DB::statement("ALTER TABLE class_requests ADD CONSTRAINT class_requests_times_known CHECK (times_of_day = '' OR times_of_day ~ '^{$times}(,{$times})*\$')");
        DB::statement("ALTER TABLE class_requests ADD CONSTRAINT class_requests_ended_as_known CHECK ((ended_at IS NULL AND ended_as IS NULL) OR (ended_at IS NOT NULL AND ended_as IN ('scheduled', 'withdrawn', 'closed')))");
        DB::statement("ALTER TABLE class_requests ADD CONSTRAINT class_requests_event_when_scheduled CHECK (event_id IS NULL OR ended_as = 'scheduled')");
        DB::statement('CREATE UNIQUE INDEX class_requests_one_open_per_course ON class_requests (person_id, course_id) WHERE ended_at IS NULL AND course_id IS NOT NULL');
    }
};
