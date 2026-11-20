<?php

/*
 * A course keeps its roster scope (docs/design.md EVT-1): whom its instructors see, the people registered
 * for their classes or with them the members who have not completed it. Every course there already takes
 * `registered` as the column is added, and the column keeps no default, since a course is always made with
 * its roster scope. The answer of createCourse gains the field, so the answers kept for a repeat of it,
 * which hold the shape of before, are forgotten: it is the one operation that keeps a course's answer.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operation whose kept answers hold the shape of before. */
    private const string KEPT_ANSWERS = 'createCourse';

    /**
     * Add the roster scope, and forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE courses ADD COLUMN roster_scope text NOT NULL DEFAULT 'registered'");
        DB::statement('ALTER TABLE courses ALTER COLUMN roster_scope DROP DEFAULT');
        DB::statement("ALTER TABLE courses ADD CONSTRAINT courses_roster_scope_value CHECK (roster_scope IN ('registered', 'notCompleted'))");
        DB::table('idempotency_keys')->where('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
