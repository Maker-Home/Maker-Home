<?php

/*
 * The integration key that canceled a registration for an event (docs/design.md EVT-7, API-22): a key
 * given the permission to cancel registrations cancels any as an admin does, and the registration records
 * the key as who canceled it. The table gains `canceled_by_integration_key_id`, the key, null for a cancel
 * a person made or the system's own. A check holds that at most one of the two is set; neither means the
 * system canceled it. Every row on file keeps its person and names no key. No foreign key acts (R51). Safe
 * to run again.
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
        if (! Schema::hasColumn('event_registrations', 'canceled_by_integration_key_id')) {
            Schema::table('event_registrations', function (Blueprint $table): void {
                $table->foreignId('canceled_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('canceled_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE event_registrations DROP CONSTRAINT IF EXISTS event_registrations_one_canceled_by');
        DB::statement('ALTER TABLE event_registrations ADD CONSTRAINT event_registrations_one_canceled_by CHECK (canceled_by_person_id IS NULL OR canceled_by_integration_key_id IS NULL)');
    }
};
