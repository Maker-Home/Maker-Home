<?php

/*
 * The integration key that released the credit a payment left awaiting a decision (docs/design.md PAY-41,
 * API-22): a key given the permission to pay out credit releases it, and the release records the key as
 * who released it. `released_by_person_id` may now be null, and the ledger table gains
 * `released_by_integration_key_id`, written once when the release is added and never changed: the
 * table's guard against change is left as it is, so only the person's column moves in a merge. A release
 * is always made by someone, so a check holds that exactly one of the two is set. Every row on file keeps
 * its person and names no key. No foreign key acts (R51). Safe to run again.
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
        DB::statement('ALTER TABLE credit_releases ALTER COLUMN released_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('credit_releases', 'released_by_integration_key_id')) {
            Schema::table('credit_releases', function (Blueprint $table): void {
                $table->foreignId('released_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('released_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE credit_releases DROP CONSTRAINT IF EXISTS credit_releases_one_released_by');
        DB::statement('ALTER TABLE credit_releases ADD CONSTRAINT credit_releases_one_released_by CHECK ((released_by_person_id IS NULL) <> (released_by_integration_key_id IS NULL))');
    }
};
