<?php

/*
 * Instructor applications (docs/design.md EVT-41): `instructor_applications`, a record.
 *
 * An application names the person who asks to be evaluated to teach a course, and the course, with a few
 * words of theirs on what they know of it. It ends once, as accepted, declined or withdrawn: when, by whom
 * and an admin's reason. Whether it is open is worked out from how it ended. One open application is held
 * for one person and one course, by the database. No column has a default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of applications.
     */
    public function up(): void
    {
        Schema::create('instructor_applications', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('course_id')->constrained('courses');
            $table->text('note');
            $table->timestampTz('ended_at', 6)->nullable();
            $table->text('ended_as')->nullable();
            $table->foreignId('ended_by_person_id')->nullable()->constrained('people');
            $table->text('end_reason')->nullable();
            $table->timestampsTz(6);

            $table->index('person_id');
            $table->index('course_id');
        });
        DB::statement("ALTER TABLE instructor_applications ADD CONSTRAINT instructor_applications_ended_as_known CHECK ((ended_at IS NULL AND ended_as IS NULL) OR (ended_at IS NOT NULL AND ended_as IN ('accepted', 'declined', 'withdrawn')))");
        DB::statement('CREATE UNIQUE INDEX instructor_applications_one_open ON instructor_applications (person_id, course_id) WHERE ended_at IS NULL');
    }
};
