<?php

/*
 * The integration key that made a report schedule (docs/design.md REP-5, API-22): a key given the
 * permission to manage schedules makes one, and the schedule records the key. `made_by_person_id` may now
 * be null, beside `made_by_integration_key_id`. A schedule is always made by someone, so exactly one of
 * the two is set. Every row on file keeps its person and names no key. No foreign key acts (R51). Safe to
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
        DB::statement('ALTER TABLE report_schedules ALTER COLUMN made_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('report_schedules', 'made_by_integration_key_id')) {
            Schema::table('report_schedules', function (Blueprint $table): void {
                $table->foreignId('made_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('made_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE report_schedules DROP CONSTRAINT IF EXISTS report_schedules_one_made_by');
        DB::statement('ALTER TABLE report_schedules ADD CONSTRAINT report_schedules_one_made_by CHECK ((made_by_person_id IS NULL) <> (made_by_integration_key_id IS NULL))');
    }
};
