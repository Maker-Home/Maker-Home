<?php

/*
 * Units of an item included with a plan (docs/design.md SVC-11, MEM-3): a plan can include a number of
 * units of an item without charge, for the membership as a whole. Each row of `item_included_units` is
 * data on the item, as a price is: the item, the plan, how many units, one or more, and whether it is
 * offered, one offered row at most for an item and a plan. A row taken off that a term names is kept as
 * not offered, as a price taken off is, so the term still names its plan.
 *
 * A term given under a row is a span of `recurring_item_periods` that names the row in
 * `item_included_unit_id`, and the membership it was given under in `membership_id`, which is what a
 * household's shared number is counted by. A span is paid by a line or given under a row, never both, and
 * names its membership exactly when it names a row. A span with neither stays what it was: a part of a
 * term an admin gave without charge, or one an import brought.
 *
 * Like every record table, the new one has no default but its key and public id, and no reference acts on
 * anything (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of included units, name a row and a membership on a span, and hold the rules.
     */
    public function up(): void
    {
        if (! Schema::hasTable('item_included_units')) {
            Schema::create('item_included_units', function (Blueprint $table): void {
                $table->id();
                $table->text('public_id')->unique();
                $table->foreignId('item_id')->constrained('items');
                $table->foreignId('plan_id')->constrained('plans');
                $table->integer('units');
                $table->boolean('offered');
                $table->timestampsTz(6);

                $table->index('item_id');
                $table->index('plan_id');
            });
        }
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS item_included_units_offered_once ON item_included_units (item_id, plan_id) WHERE offered');
        DB::statement('ALTER TABLE item_included_units DROP CONSTRAINT IF EXISTS item_included_units_at_least_one');
        DB::statement('ALTER TABLE item_included_units ADD CONSTRAINT item_included_units_at_least_one CHECK (units >= 1)');

        if (! Schema::hasColumn('recurring_item_periods', 'item_included_unit_id')) {
            Schema::table('recurring_item_periods', function (Blueprint $table): void {
                $table->foreignId('item_included_unit_id')->nullable()->constrained('item_included_units');
                $table->index('item_included_unit_id');
            });
        }
        if (! Schema::hasColumn('recurring_item_periods', 'membership_id')) {
            Schema::table('recurring_item_periods', function (Blueprint $table): void {
                $table->foreignId('membership_id')->nullable()->constrained('memberships');
                $table->index('membership_id');
            });
        }
        DB::statement('ALTER TABLE recurring_item_periods DROP CONSTRAINT IF EXISTS recurring_item_periods_paid_or_included');
        DB::statement('ALTER TABLE recurring_item_periods ADD CONSTRAINT recurring_item_periods_paid_or_included CHECK (invoice_line_id IS NULL OR item_included_unit_id IS NULL)');
        DB::statement('ALTER TABLE recurring_item_periods DROP CONSTRAINT IF EXISTS recurring_item_periods_membership_of_plan_row');
        DB::statement('ALTER TABLE recurring_item_periods ADD CONSTRAINT recurring_item_periods_membership_of_plan_row CHECK ((item_included_unit_id IS NULL) = (membership_id IS NULL))');
    }
};
