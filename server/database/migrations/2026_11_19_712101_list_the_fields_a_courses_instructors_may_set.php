<?php

/*
 * A course lists the fields of a person its instructors may set for its students (docs/design.md EVT-1,
 * MEM-13): `course_editable_fields`, one row for each field on a course's list, in the list's order. A
 * field is a person's own (`privatePhoto`, `dateOfBirth`, `emergencyContact`) or one of the organization's
 * fields (`profileField`), which names the field exactly then. A course lists a field once. A record,
 * audited, with a public id; no column has a default and no reference acts by itself (R51). Every course
 * there lists none. The answer of createCourse gains the list, so the answers kept for a repeat of it are
 * forgotten: it is the one operation that keeps a course's answer. Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The table. */
    private const string TABLE = 'course_editable_fields';

    /** The operation whose kept answers hold the shape of before. */
    private const string KEPT_ANSWERS = 'createCourse';

    /**
     * Make the table, and forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, static function (Blueprint $table): void {
                $table->id();
                $table->text('public_id')->unique();
                $table->foreignId('course_id')->constrained('courses');
                $table->text('field');
                $table->foreignId('profile_field_id')->nullable()->constrained('profile_fields');
                $table->smallInteger('position');
                $table->timestampsTz(6);

                $table->index('profile_field_id');
            });
            DB::statement('ALTER TABLE '.self::TABLE." ADD CONSTRAINT course_editable_fields_field_value CHECK (field IN ('privatePhoto', 'dateOfBirth', 'emergencyContact', 'profileField'))");
            DB::statement('ALTER TABLE '.self::TABLE." ADD CONSTRAINT course_editable_fields_profile_field_exactly CHECK ((field = 'profileField') = (profile_field_id IS NOT NULL))");
            DB::statement('ALTER TABLE '.self::TABLE.' ADD CONSTRAINT course_editable_fields_position_not_below_nothing CHECK (position >= 0)');
            DB::statement('ALTER TABLE '.self::TABLE.' ADD CONSTRAINT course_editable_fields_once UNIQUE NULLS NOT DISTINCT (course_id, field, profile_field_id)');
        }
        DB::table('idempotency_keys')->where('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
