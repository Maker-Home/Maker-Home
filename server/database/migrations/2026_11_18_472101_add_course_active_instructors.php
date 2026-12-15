<?php

/*
 * Who is active for each course (docs/design.md CERT-11): `course_active_instructors`, a row for a course
 * and a person chosen from its list of instructors, the holders of the certification it names for its
 * teachers. A row means active, and a person is active only while they have one and are on the list, so
 * nothing is stored that the holdings already say (P6). One row for a course and a person. Who marked, and
 * when, is the audit trail's.
 *
 * Every holding not revoked of a certification a course names for its teachers, whatever its state, is
 * given a row, as the system's doing through the audit path: everyone on a list is active, as everyone was
 * told before, and a holder whose holding has expired is active again once it is renewed. A fresh install
 * has no holding yet when this runs, and makes no row.
 *
 * Like every record table, it has no default but its key and public id, and its references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table, and a row for each holder of the certification of a course's teachers.
     */
    public function up(): void
    {
        Schema::create('course_active_instructors', static function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('course_id')->constrained('courses');
            $table->foreignId('person_id')->constrained('people');
            $table->timestampsTz(6);

            $table->unique(['course_id', 'person_id']);
            $table->index('person_id');
        });
    }
};
