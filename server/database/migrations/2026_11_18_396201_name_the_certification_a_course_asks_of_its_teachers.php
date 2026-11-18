<?php

/*
 * Who may teach a course (docs/design.md CERT-11): the certification a course names for its teachers,
 * null until the course has had an instructor. A course's instructors are the people who hold it, current
 * or due for renewal, worked out each time from their holdings, and no list of them is kept (P6). One
 * certification is named by one course at most. Like every reference of a record table, it acts on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column.
     */
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $courses): void {
            $courses->foreignId('instructor_certification_id')->nullable()->unique()->constrained('certifications');
        });
    }
};
