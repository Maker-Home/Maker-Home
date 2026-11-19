<?php

/*
 * The integration key that confirmed a unit found empty (docs/design.md SVC-8, API-22): a key given the permission confirms one, and the release records the key. `unit_releases` gains `confirmed_by_integration_key_id`, beside `confirmed_by_person_id`, which may already be null. A release the system writes sets neither column. At most one of the two is
 * set. Every row on file keeps its person and names no key. No foreign key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, and hold that at most one is set.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('unit_releases', 'confirmed_by_integration_key_id')) {
            Schema::table('unit_releases', function (Blueprint $table): void {
                $table->foreignId('confirmed_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('confirmed_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE unit_releases DROP CONSTRAINT IF EXISTS unit_releases_one_confirmed_by');
        DB::statement('ALTER TABLE unit_releases ADD CONSTRAINT unit_releases_one_confirmed_by CHECK (confirmed_by_person_id IS NULL OR confirmed_by_integration_key_id IS NULL)');
    }
};
