<?php

/*
 * The integration key that suspended a person or lifted a suspension (docs/design.md MEM-10, API-22): a
 * key given the permission to suspend people suspends and reinstates them, and the suspension records the
 * key. `suspended_by_person_id` may now be null, and the table gains `suspended_by_integration_key_id`
 * and `lifted_by_integration_key_id`. A suspension is always made by someone, so exactly one of its
 * suspenders is set. A suspension that runs out by itself names nobody who lifted it, so at most one of
 * its lifters is set. Every row on file keeps its person and names no key. No foreign key acts (R51).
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
     * Add the key's column beside the person's, and hold that they fit together.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE suspensions ALTER COLUMN suspended_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('suspensions', 'suspended_by_integration_key_id')) {
            Schema::table('suspensions', function (Blueprint $table): void {
                $table->foreignId('suspended_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('suspended_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE suspensions DROP CONSTRAINT IF EXISTS suspensions_one_suspended_by');
        DB::statement('ALTER TABLE suspensions ADD CONSTRAINT suspensions_one_suspended_by CHECK ((suspended_by_person_id IS NULL) <> (suspended_by_integration_key_id IS NULL))');
        if (! Schema::hasColumn('suspensions', 'lifted_by_integration_key_id')) {
            Schema::table('suspensions', function (Blueprint $table): void {
                $table->foreignId('lifted_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('lifted_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE suspensions DROP CONSTRAINT IF EXISTS suspensions_one_lifted_by');
        DB::statement('ALTER TABLE suspensions ADD CONSTRAINT suspensions_one_lifted_by CHECK (lifted_by_person_id IS NULL OR lifted_by_integration_key_id IS NULL)');
    }
};
