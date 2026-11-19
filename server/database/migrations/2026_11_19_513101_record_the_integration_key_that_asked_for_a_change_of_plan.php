<?php

/*
 * The integration key that asked for a change of plan (docs/design.md PAY-40, PAY-41, API-22): a key given
 * the permission changes any membership's plan, and the change records the key as who asked for it.
 * `requested_by_person_id` may now be null, and the table gains `requested_by_integration_key_id`. A
 * change is always asked for by someone, so a check holds that exactly one of the two is set. Every row on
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
        DB::statement('ALTER TABLE membership_plan_changes ALTER COLUMN requested_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('membership_plan_changes', 'requested_by_integration_key_id')) {
            Schema::table('membership_plan_changes', function (Blueprint $table): void {
                $table->foreignId('requested_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('requested_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE membership_plan_changes DROP CONSTRAINT IF EXISTS membership_plan_changes_one_requested_by');
        DB::statement('ALTER TABLE membership_plan_changes ADD CONSTRAINT membership_plan_changes_one_requested_by CHECK ((requested_by_person_id IS NULL) <> (requested_by_integration_key_id IS NULL))');
    }
};
