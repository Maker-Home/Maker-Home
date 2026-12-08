<?php

/*
 * A plan whose first term starts after a course (docs/design.md MEM-24): a plan may name the course its
 * first term starts after (`plans.first_term_course_id`), and a membership's first term on such a plan has no
 * last day on its line until it starts. So a membership term's line on an invoice or a purchase may carry its
 * first day with no last day, and a span's correction may be recorded by the start, `courseCompleted` or
 * `limitReached`. The plan's course acts on nothing on delete or on update, as every reference of a record
 * table does: a course is retired and never deleted.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the plan's course, let a membership term's line have no last day, and widen what records a correction.
     */
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->unsignedBigInteger('first_term_course_id')->nullable();
            $table->foreign('first_term_course_id')->references('id')->on('courses');
            $table->index('first_term_course_id');
        });
        DB::statement('ALTER TABLE invoice_lines DROP CONSTRAINT invoice_lines_term_whole');
        DB::statement("ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_term_whole CHECK (((term_starts_on IS NULL) = (term_ends_on IS NULL) OR (type = 'membershipTerm' AND term_starts_on IS NOT NULL)) AND (term_ends_on IS NULL OR term_ends_on >= term_starts_on))");
        DB::statement('ALTER TABLE purchase_lines DROP CONSTRAINT purchase_lines_term_together');
        DB::statement("ALTER TABLE purchase_lines ADD CONSTRAINT purchase_lines_term_together CHECK ((starts_on IS NULL) = (ends_on IS NULL) OR (type = 'membershipTerm' AND starts_on IS NOT NULL))");
        DB::statement('ALTER TABLE membership_period_corrections DROP CONSTRAINT membership_period_corrections_source_known');
        DB::statement("ALTER TABLE membership_period_corrections ADD CONSTRAINT membership_period_corrections_source_known CHECK (recorded_by IN ('payment', 'import', 'assignment', 'courseCompleted', 'limitReached'))");
    }
};
