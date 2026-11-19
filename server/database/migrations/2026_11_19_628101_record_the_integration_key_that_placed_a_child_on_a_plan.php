<?php

/*
 * The integration key that placed a person in a household (docs/design.md MEM-2, MEM-17, API-22): a key
 * given the permission to manage the people on a plan places a child on it, and a place taken up from a
 * key's invitation, and the place records the key as who added the person. The table gains
 * `added_by_integration_key_id`, null where a person or the system placed them. A check holds that at most
 * one of the two is set; neither means the system. Every row on file keeps its person and names no key.
 * No foreign key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, and hold that they fit together.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('household_members', 'added_by_integration_key_id')) {
            Schema::table('household_members', function (Blueprint $table): void {
                $table->foreignId('added_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('added_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE household_members DROP CONSTRAINT IF EXISTS household_members_one_added_by');
        DB::statement('ALTER TABLE household_members ADD CONSTRAINT household_members_one_added_by CHECK (added_by_person_id IS NULL OR added_by_integration_key_id IS NULL)');
    }
};
