<?php

/*
 * The integration key that recorded an identity check (docs/design.md MEM-18, API-22): a key given the
 * permission records a check, and the check names the key. `checked_by_person_id` may now be null,
 * beside `checked_by_integration_key_id`. A check is always recorded by someone, so exactly one of the two
 * is set. Every row on file keeps its person and names no key. No foreign key acts (R51). Safe to run
 * again.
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
        DB::statement('ALTER TABLE identity_checks ALTER COLUMN checked_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('identity_checks', 'checked_by_integration_key_id')) {
            Schema::table('identity_checks', function (Blueprint $table): void {
                $table->foreignId('checked_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('checked_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE identity_checks DROP CONSTRAINT IF EXISTS identity_checks_one_checked_by');
        DB::statement('ALTER TABLE identity_checks ADD CONSTRAINT identity_checks_one_checked_by CHECK ((checked_by_person_id IS NULL) <> (checked_by_integration_key_id IS NULL))');
    }
};
