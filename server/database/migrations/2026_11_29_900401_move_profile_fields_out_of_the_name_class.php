<?php

/*
 * A field the organization defines is no longer seen in the name class (docs/design.md MEM-13, SEC-10): the
 * name class holds a person's id and display name alone, which every person signed in sees. A field marked
 * as seen with the name moves to the profile class, seen as contact details are, and `profile_fields`
 * holds only the two classes a field may be in. The answers kept for a repeat of the operations that take
 * or give a field's class or a person's values, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createProfileField', 'changeProfileField', 'setPersonProfileFields'];

    /**
     * Move the fields of the name class to the profile class, and hold the column to the two classes.
     */
    public function up(): void
    {
        DB::table('profile_fields')->where('visibility', 'name')->update(['visibility' => 'profile']);
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();

        DB::statement("ALTER TABLE profile_fields ADD CONSTRAINT profile_fields_visibility_value CHECK (visibility IN ('profile', 'admin'))");
    }
};
