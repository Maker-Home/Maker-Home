<?php

/*
 * A field the organization defines has a type (docs/design.md MEM-13): a line of text, a number, a date,
 * yes or no, one choice from a list, or several choices from it, chosen when it is made and never changed.
 * `profile_fields` gains `type`, one of the six, and `choices`, the list in the order people see it, set
 * exactly for the two types that choose from one. A person's value (`profile_field_values.value`) is held in
 * its type's JSON form: a string, a number, true or false, or a list of strings.
 *
 * Every field and value there is removed first, with the courses' rows that name a field, since a value of
 * before has no type; and the answers kept for a repeat of making a field, which hold the shape of before,
 * are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operation whose kept answers hold the shape of before. */
    private const string KEPT_ANSWERS = 'createProfileField';

    /**
     * Remove the fields and values of before, then give a field its type and choices and a value its JSON
     * form.
     */
    public function up(): void
    {
        DB::table('course_editable_fields')->whereNotNull('profile_field_id')->delete();
        DB::table('profile_field_values')->delete();
        DB::table('profile_fields')->delete();
        DB::table('idempotency_keys')->where('operation_id', self::KEPT_ANSWERS)->delete();

        DB::statement('ALTER TABLE profile_fields ADD COLUMN type text NOT NULL');
        DB::statement('ALTER TABLE profile_fields ADD COLUMN choices jsonb NULL');
        DB::statement("ALTER TABLE profile_fields ADD CONSTRAINT profile_fields_type_value CHECK (type IN ('text', 'number', 'date', 'boolean', 'choice', 'multipleChoice'))");
        DB::statement("ALTER TABLE profile_fields ADD CONSTRAINT profile_fields_choices_exactly CHECK ((type IN ('choice', 'multipleChoice')) = (choices IS NOT NULL) AND (choices IS NULL OR jsonb_typeof(choices) = 'array'))");
        DB::statement('ALTER TABLE profile_field_values ALTER COLUMN value TYPE jsonb USING to_jsonb(value)');
    }
};
