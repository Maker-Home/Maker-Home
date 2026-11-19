<?php

/*
 * Units of an item included with a role or a certification (docs/design.md SVC-11): a row of
 * `item_included_units` is included with exactly one of a plan, a role or a certification, so `plan_id`
 * may now be empty and the row names a role in `role_id` or a certification in `certification_id`. One
 * offered row at most for an item and a role, and for an item and a certification, as for a plan. A
 * role's or a certification's number is for the person who holds it, so a span given under such a row
 * names no membership: a span names a membership only where it names a row, and the plan's row is the one
 * that asks for it, which the code holds.
 *
 * No reference acts on anything (R51). The certification's column is added last, which is what the code
 * asks to know whether the migration has run. Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Name a role or a certification on a row, and hold the rules.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('item_included_units', 'role_id')) {
            Schema::table('item_included_units', function (Blueprint $table): void {
                $table->foreignId('role_id')->nullable()->constrained('roles');
                $table->index('role_id');
            });
        }
        if (! Schema::hasColumn('item_included_units', 'certification_id')) {
            Schema::table('item_included_units', function (Blueprint $table): void {
                $table->foreignId('certification_id')->nullable()->constrained('certifications');
                $table->index('certification_id');
            });
        }
        DB::statement('ALTER TABLE item_included_units ALTER COLUMN plan_id DROP NOT NULL');
        DB::statement('ALTER TABLE item_included_units DROP CONSTRAINT IF EXISTS item_included_units_one_record');
        DB::statement('ALTER TABLE item_included_units ADD CONSTRAINT item_included_units_one_record CHECK (num_nonnulls(plan_id, role_id, certification_id) = 1)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS item_included_units_role_offered_once ON item_included_units (item_id, role_id) WHERE offered AND role_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS item_included_units_certification_offered_once ON item_included_units (item_id, certification_id) WHERE offered AND certification_id IS NOT NULL');

        DB::statement('ALTER TABLE recurring_item_periods DROP CONSTRAINT IF EXISTS recurring_item_periods_membership_of_plan_row');
        DB::statement('ALTER TABLE recurring_item_periods DROP CONSTRAINT IF EXISTS recurring_item_periods_membership_under_a_row');
        DB::statement('ALTER TABLE recurring_item_periods ADD CONSTRAINT recurring_item_periods_membership_under_a_row CHECK (membership_id IS NULL OR item_included_unit_id IS NOT NULL)');
    }
};
