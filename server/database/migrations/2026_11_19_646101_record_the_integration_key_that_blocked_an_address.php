<?php

/*
 * The integration key that blocked an address (docs/design.md SEC-63, API-22): a key given the permission
 * to block addresses blocks one, and the block records the key. `blocked_by_person`, the public id of a
 * person, may now be null, and the table gains `blocked_by_integration_key_id`. A block is always made by
 * someone, so exactly one of the two is set. Every row on file keeps its person and names no key. No
 * foreign key acts (R51). Safe to run again.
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
        DB::statement('ALTER TABLE blocked_addresses ALTER COLUMN blocked_by_person DROP NOT NULL');
        if (! Schema::hasColumn('blocked_addresses', 'blocked_by_integration_key_id')) {
            Schema::table('blocked_addresses', function (Blueprint $table): void {
                $table->foreignId('blocked_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('blocked_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE blocked_addresses DROP CONSTRAINT IF EXISTS blocked_addresses_one_blocked_by');
        DB::statement('ALTER TABLE blocked_addresses ADD CONSTRAINT blocked_addresses_one_blocked_by CHECK ((blocked_by_person IS NULL) <> (blocked_by_integration_key_id IS NULL))');
    }
};
