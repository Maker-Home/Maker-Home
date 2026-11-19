<?php

/*
 * The integration key that recorded an ID check for a change of sign-in address (docs/design.md MEM-21,
 * API-22): a key given the permission changes another person's sign-in address, and the check records
 * the key. `seen_by_person_id` may now be null, beside `seen_by_integration_key_id`. A check is always
 * recorded by someone, so exactly one of the two is set. Every row on file keeps its person and names no
 * key. No foreign key acts (R51). Safe to run again.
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
        DB::statement('ALTER TABLE sign_in_address_checks ALTER COLUMN seen_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('sign_in_address_checks', 'seen_by_integration_key_id')) {
            Schema::table('sign_in_address_checks', function (Blueprint $table): void {
                $table->foreignId('seen_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('seen_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE sign_in_address_checks DROP CONSTRAINT IF EXISTS sign_in_address_checks_one_seen_by');
        DB::statement('ALTER TABLE sign_in_address_checks ADD CONSTRAINT sign_in_address_checks_one_seen_by CHECK ((seen_by_person_id IS NULL) <> (seen_by_integration_key_id IS NULL))');
    }
};
