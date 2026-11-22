<?php

/*
 * A line of what an instructor earned is no longer questioned in the system (docs/design.md INS-5, INS-7):
 * an instructor who thinks a line is wrong tells the treasurer, who changes it. The table of the questions,
 * `instructor_earning_questions`, is dropped with its rows.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drop the table of the questions.
     */
    public function up(): void
    {
        Schema::drop('instructor_earning_questions');
    }
};
