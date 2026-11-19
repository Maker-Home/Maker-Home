<?php

/*
 * The integration key that ended an offer to teach (docs/design.md EVT-18, API-22): a key given the
 * permission to decide offers accepts or declines one, and the offer records the key as who ended it. The
 * table gains `ended_by_integration_key_id`, the key, null for an end a person made or the system's own. A
 * check holds that at most one of the two is set; neither means the system ended it, or that it is open.
 * Every row on file keeps its person and names no key. No foreign key acts (R51). Safe to run again.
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
        if (! Schema::hasColumn('teaching_offers', 'ended_by_integration_key_id')) {
            Schema::table('teaching_offers', function (Blueprint $table): void {
                $table->foreignId('ended_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('ended_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE teaching_offers DROP CONSTRAINT IF EXISTS teaching_offers_one_ended_by');
        DB::statement('ALTER TABLE teaching_offers ADD CONSTRAINT teaching_offers_one_ended_by CHECK (ended_by_person_id IS NULL OR ended_by_integration_key_id IS NULL)');
    }
};
