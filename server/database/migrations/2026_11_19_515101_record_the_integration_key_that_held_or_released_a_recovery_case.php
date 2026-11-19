<?php

/*
 * The integration key that held or released a recovery case (docs/design.md PAY-26, API-22): a key given
 * the permission to work recovery cases holds and releases them, and the hold records the key.
 * `held_by_person_id` may now be null, and the table gains `held_by_integration_key_id` and
 * `released_by_integration_key_id`. A hold is always made by someone, so exactly one of its holders is
 * set. `recovery_holds_released_by_whom` is made again: a hold not released names no releaser, and one
 * released names exactly one, a person or a key. Every row on file keeps its person and names no key. No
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
        DB::statement('ALTER TABLE recovery_holds ALTER COLUMN held_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('recovery_holds', 'held_by_integration_key_id')) {
            Schema::table('recovery_holds', function (Blueprint $table): void {
                $table->foreignId('held_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('held_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE recovery_holds DROP CONSTRAINT IF EXISTS recovery_holds_one_held_by');
        DB::statement('ALTER TABLE recovery_holds ADD CONSTRAINT recovery_holds_one_held_by CHECK ((held_by_person_id IS NULL) <> (held_by_integration_key_id IS NULL))');
        if (! Schema::hasColumn('recovery_holds', 'released_by_integration_key_id')) {
            Schema::table('recovery_holds', function (Blueprint $table): void {
                $table->foreignId('released_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('released_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE recovery_holds DROP CONSTRAINT IF EXISTS recovery_holds_one_released_by');
        DB::statement('ALTER TABLE recovery_holds ADD CONSTRAINT recovery_holds_one_released_by CHECK (released_by_person_id IS NULL OR released_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE recovery_holds DROP CONSTRAINT IF EXISTS recovery_holds_released_by_whom');
        DB::statement('ALTER TABLE recovery_holds ADD CONSTRAINT recovery_holds_released_by_whom CHECK ((released_at IS NULL) = (released_by_person_id IS NULL AND released_by_integration_key_id IS NULL))');
    }
};
