<?php

/*
 * The integration key that took an area out of service (docs/design.md ACC-12, API-22): a key given the permission marks one, and the mark records the key. `areas` gains `out_of_service_by_integration_key_id`, beside `out_of_service_by_person_id`, which may already be null. An area in service sets neither column. At most one of the two is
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
        if (! Schema::hasColumn('areas', 'out_of_service_by_integration_key_id')) {
            Schema::table('areas', function (Blueprint $table): void {
                $table->foreignId('out_of_service_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('out_of_service_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE areas DROP CONSTRAINT IF EXISTS areas_one_out_of_service_by');
        DB::statement('ALTER TABLE areas ADD CONSTRAINT areas_one_out_of_service_by CHECK (out_of_service_by_person_id IS NULL OR out_of_service_by_integration_key_id IS NULL)');
    }
};
