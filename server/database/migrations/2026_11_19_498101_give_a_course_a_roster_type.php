<?php

/*
 * A course keeps its roster type (docs/design.md EVT-1): which page its classes' instructors use for each
 * class's people, as the key of a type a part declares, 1 to 64 letters and digits. Every course there
 * already takes the standard roster as the column is added, and the column keeps no default, since a
 * course is always made with its roster type. The answer of
 * createCourse gains the field, so the answers kept for a repeat of it, which hold the shape of before,
 * are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operation whose kept answers hold the shape of before. */
    private const string KEPT_ANSWERS = 'createCourse';

    /**
     * Add the roster type, and forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE courses ADD COLUMN roster_type text NOT NULL DEFAULT 'standard'");
        DB::statement('ALTER TABLE courses ALTER COLUMN roster_type DROP DEFAULT');
        DB::statement("ALTER TABLE courses ADD CONSTRAINT courses_roster_type_key CHECK (roster_type ~ '^[A-Za-z0-9]{1,64}\$')");
        DB::table('idempotency_keys')->where('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
