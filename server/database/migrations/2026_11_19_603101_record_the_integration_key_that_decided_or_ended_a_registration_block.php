<?php

/*
 * The integration key that decided or ended a block from registering (docs/design.md EVT-21, API-22): a key
 * given the permission to decide blocks approves, declines and ends one early, and the block records the
 * key. The table gains `decided_by_integration_key_id` and `ended_by_integration_key_id`, each null for an
 * act a person made or the system's own: the ladder withdraws a block as the system, and a block that runs
 * out names no ender. A check for each pair holds that at most one of the two is set.
 * `registration_blocks_decided_whole` is made again: a block that waits names no decider.
 * `registration_blocks_ended_whole` is made again: a block ended early, which keeps a reason, names exactly
 * one ender, and any other names neither. Every row on file keeps its person and names no key. No foreign
 * key acts (R51). Safe to run again.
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
        if (! Schema::hasColumn('registration_blocks', 'decided_by_integration_key_id')) {
            Schema::table('registration_blocks', function (Blueprint $table): void {
                $table->foreignId('decided_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('decided_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE registration_blocks DROP CONSTRAINT IF EXISTS registration_blocks_one_decided_by');
        DB::statement('ALTER TABLE registration_blocks ADD CONSTRAINT registration_blocks_one_decided_by CHECK (decided_by_person_id IS NULL OR decided_by_integration_key_id IS NULL)');
        if (! Schema::hasColumn('registration_blocks', 'ended_by_integration_key_id')) {
            Schema::table('registration_blocks', function (Blueprint $table): void {
                $table->foreignId('ended_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('ended_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE registration_blocks DROP CONSTRAINT IF EXISTS registration_blocks_one_ended_by');
        DB::statement('ALTER TABLE registration_blocks ADD CONSTRAINT registration_blocks_one_ended_by CHECK (ended_by_person_id IS NULL OR ended_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE registration_blocks DROP CONSTRAINT IF EXISTS registration_blocks_decided_whole');
        DB::statement("ALTER TABLE registration_blocks ADD CONSTRAINT registration_blocks_decided_whole CHECK ((state = 'pending') = (decided_at IS NULL) AND ((decided_by_person_id IS NULL AND decided_by_integration_key_id IS NULL) OR decided_at IS NOT NULL))");
        DB::statement('ALTER TABLE registration_blocks DROP CONSTRAINT IF EXISTS registration_blocks_ended_whole');
        DB::statement("ALTER TABLE registration_blocks ADD CONSTRAINT registration_blocks_ended_whole CHECK ((ended_by_person_id IS NULL AND ended_by_integration_key_id IS NULL) = (end_reason IS NULL) AND (end_reason IS NULL OR state = 'approved'))");
    }
};
