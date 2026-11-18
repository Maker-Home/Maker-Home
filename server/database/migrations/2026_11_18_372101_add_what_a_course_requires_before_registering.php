<?php

/*
 * What a course requires before registering (docs/design.md CERT-5): the certifications a person must
 * hold, current or due for renewal, before they hold a seat in a class of the course
 * (`course_required_certifications`), eight at most on a course, each named once. Whether a person holds
 * them is worked out at each registration, and no column holds it (P6). What a course grants and what it
 * refreshes stay on the certification.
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
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('course_required_certifications', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('course_id')->constrained('courses');
            $table->foreignId('certification_id')->constrained('certifications');
            $table->timestampsTz(6);

            $table->unique(['course_id', 'certification_id']);
            $table->index('certification_id');
        });
    }
};
