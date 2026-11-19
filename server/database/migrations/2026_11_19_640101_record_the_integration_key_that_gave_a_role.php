<?php

/*
 * The integration key that gave a role (docs/design.md PRM-4, API-22): a key given the global admin
 * permission gives roles, and the holding records the key. The table gains `given_by_integration_key_id`
 * beside `given_by_person_id`, which stays nullable since the command line gives a role for nobody, so at
 * most one of the two is set. Every row on file keeps its person and names no key. No foreign key acts
 * (R51). Safe to run again.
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
        if (! Schema::hasColumn('role_grants', 'given_by_integration_key_id')) {
            Schema::table('role_grants', function (Blueprint $table): void {
                $table->foreignId('given_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('given_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE role_grants DROP CONSTRAINT IF EXISTS role_grants_one_given_by');
        DB::statement('ALTER TABLE role_grants ADD CONSTRAINT role_grants_one_given_by CHECK (given_by_person_id IS NULL OR given_by_integration_key_id IS NULL)');
    }
};
