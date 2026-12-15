<?php

/*
 * A course and a general event say whether a person may change the pricing level of their registration
 * (docs/design.md EVT-44): `courses.pricing_level_change_allowed` and `events.pricing_level_change_allowed`,
 * true for every row there is, and set by the code for each new one. With the hours null and this true, the
 * record follows the organization's setting `eventPricingLevelChangeHoursBefore`; with it false, the record
 * allows no change and states no hours.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the columns and their checks.
     */
    public function up(): void
    {
        foreach (['courses', 'events'] as $table) {
            DB::statement("ALTER TABLE {$table} ADD COLUMN pricing_level_change_allowed boolean NOT NULL DEFAULT true");
            DB::statement("ALTER TABLE {$table} ALTER COLUMN pricing_level_change_allowed DROP DEFAULT");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_pricing_level_change_hours_only_where_allowed CHECK (pricing_level_change_allowed OR pricing_level_change_hours_before IS NULL)");
        }
    }
};
