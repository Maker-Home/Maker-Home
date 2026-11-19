<?php

/*
 * The integration key that decided a request to change a class (docs/design.md EVT-25, API-22): a key given
 * the permission to decide requests approves or declines one, and the request records the key as who
 * decided it. The table gains `decided_by_integration_key_id`, the key, null for a decision a person made,
 * and for an instructor's change made at once, which nobody decided. A check holds that at most one of the
 * two is set. `event_change_requests_decided_whole` is made again: a request that waits names no decider.
 * `event_change_requests_reason` is made again: only a request approved with neither decider, a change made
 * at once, goes without a reason. Every row on file keeps its person and names no key. No foreign key acts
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
        if (! Schema::hasColumn('event_change_requests', 'decided_by_integration_key_id')) {
            Schema::table('event_change_requests', function (Blueprint $table): void {
                $table->foreignId('decided_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('decided_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE event_change_requests DROP CONSTRAINT IF EXISTS event_change_requests_one_decided_by');
        DB::statement('ALTER TABLE event_change_requests ADD CONSTRAINT event_change_requests_one_decided_by CHECK (decided_by_person_id IS NULL OR decided_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE event_change_requests DROP CONSTRAINT IF EXISTS event_change_requests_decided_whole');
        DB::statement("ALTER TABLE event_change_requests ADD CONSTRAINT event_change_requests_decided_whole CHECK ((state = 'pending') = (decided_at IS NULL) AND ((decided_by_person_id IS NULL AND decided_by_integration_key_id IS NULL) OR decided_at IS NOT NULL))");
        DB::statement('ALTER TABLE event_change_requests DROP CONSTRAINT IF EXISTS event_change_requests_reason');
        DB::statement("ALTER TABLE event_change_requests ADD CONSTRAINT event_change_requests_reason CHECK (reason IS NOT NULL OR (state = 'approved' AND decided_by_person_id IS NULL AND decided_by_integration_key_id IS NULL))");
    }
};
