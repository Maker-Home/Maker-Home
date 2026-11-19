<?php

/*
 * The integration key that ended an instructor application (docs/design.md EVT-41, API-22): a key given the
 * permission to decide applications accepts or declines one, and the application records the key as who
 * ended it. The table gains `ended_by_integration_key_id`, the key, null for an end a person made or the
 * system's own. A check holds that at most one of the two is set; neither means the system ended it, or
 * that it is open. Every row on file keeps its person and names no key. No foreign key acts (R51). Safe to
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
        if (! Schema::hasColumn('instructor_applications', 'ended_by_integration_key_id')) {
            Schema::table('instructor_applications', function (Blueprint $table): void {
                $table->foreignId('ended_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('ended_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE instructor_applications DROP CONSTRAINT IF EXISTS instructor_applications_one_ended_by');
        DB::statement('ALTER TABLE instructor_applications ADD CONSTRAINT instructor_applications_one_ended_by CHECK (ended_by_person_id IS NULL OR ended_by_integration_key_id IS NULL)');
    }
};
