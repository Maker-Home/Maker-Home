<?php

/*
 * The integration key that invited a person to a plan (docs/design.md MEM-2, API-22): a key given the
 * permission to manage the people on a plan adds an adult by an invitation, and the invitation records
 * the key as who invited them. `invited_by_person_id` may now be null, and the table gains
 * `invited_by_integration_key_id`. An invitation is always made by someone, so a check holds that exactly
 * one of the two is set. Every row on file keeps its person and names no key. No foreign key acts (R51).
 * Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, and hold that exactly one of them is set.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE membership_invitations ALTER COLUMN invited_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('membership_invitations', 'invited_by_integration_key_id')) {
            Schema::table('membership_invitations', function (Blueprint $table): void {
                $table->foreignId('invited_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('invited_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE membership_invitations DROP CONSTRAINT IF EXISTS membership_invitations_one_invited_by');
        DB::statement('ALTER TABLE membership_invitations ADD CONSTRAINT membership_invitations_one_invited_by CHECK ((invited_by_person_id IS NULL) <> (invited_by_integration_key_id IS NULL))');
    }
};
