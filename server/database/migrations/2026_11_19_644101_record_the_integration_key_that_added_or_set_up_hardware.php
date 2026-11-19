<?php

/*
 * The integration key that added a piece of hardware or started its set-up (docs/design.md HW-3, API-22):
 * a key given the permission to manage hardware adds a piece and starts its set-up, and the piece records
 * the key. The table gains `added_by_integration_key_id` and `set_up_by_integration_key_id` beside the
 * person's columns, which stay nullable since a piece may name nobody on record, so at most one of each
 * pair is set. Every row on file keeps its person and names no key. No foreign key acts (R51). Safe to
 * run again.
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
        if (! Schema::hasColumn('hardware', 'added_by_integration_key_id')) {
            Schema::table('hardware', function (Blueprint $table): void {
                $table->foreignId('added_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('added_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE hardware DROP CONSTRAINT IF EXISTS hardware_one_added_by');
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_one_added_by CHECK (added_by_person_id IS NULL OR added_by_integration_key_id IS NULL)');
        if (! Schema::hasColumn('hardware', 'set_up_by_integration_key_id')) {
            Schema::table('hardware', function (Blueprint $table): void {
                $table->foreignId('set_up_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('set_up_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE hardware DROP CONSTRAINT IF EXISTS hardware_one_set_up_by');
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_one_set_up_by CHECK (set_up_by_person_id IS NULL OR set_up_by_integration_key_id IS NULL)');
    }
};
