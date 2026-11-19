<?php

/*
 * The integration key that scheduled a job (docs/design.md OPS-12, API-22): a key given the permission to
 * schedule jobs puts one on the schedule, and the row records the key. The table gains
 * `scheduled_by_integration_key_id` beside `scheduled_by_person`, the public id of a person, which the
 * system leaves empty when it schedules a job for itself, so at most one of the two is set. Every row on
 * file keeps its person and names no key. No foreign key acts (R51). Safe to run again.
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
        if (! Schema::hasColumn('scheduled_jobs', 'scheduled_by_integration_key_id')) {
            Schema::table('scheduled_jobs', function (Blueprint $table): void {
                $table->foreignId('scheduled_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('scheduled_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE scheduled_jobs DROP CONSTRAINT IF EXISTS scheduled_jobs_one_scheduled_by');
        DB::statement('ALTER TABLE scheduled_jobs ADD CONSTRAINT scheduled_jobs_one_scheduled_by CHECK (scheduled_by_person IS NULL OR scheduled_by_integration_key_id IS NULL)');
    }
};
