<?php

/*
 * A change of a membership's plan (docs/design.md MEM-7, PAY-38 to PAY-44): each change, a record in
 * `membership_plan_changes`, with the plan it moves from and to, its state, the day it takes effect, who
 * asked for it, and for a change made at once the invoice of its two lines and the charge ordered for it.
 * The plan of a membership on a day is worked out from the changes in effect by that day, so nothing stores
 * the present plan a second time (P6). One change waiting to take effect, pending or scheduled, is held for
 * one membership by the database, so of two asked at once one is written and the other refused. No column
 * has a default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of the changes of plan.
     */
    public function up(): void
    {
        Schema::create('membership_plan_changes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('membership_id')->constrained('memberships');
            $table->foreignId('from_plan_id')->constrained('plans');
            $table->foreignId('to_plan_id')->constrained('plans');
            $table->text('state');
            $table->date('effective_on');
            $table->foreignId('invoice_id')->nullable()->constrained('invoices');
            $table->foreignId('charge_id')->nullable()->constrained('charges');
            $table->foreignId('requested_by_person_id')->constrained('people');
            $table->timestampsTz(6);

            $table->index('membership_id');
            $table->index('requested_by_person_id');
        });
        DB::statement("ALTER TABLE membership_plan_changes ADD CONSTRAINT membership_plan_changes_state_known CHECK (state IN ('pending', 'scheduled', 'applied', 'failed', 'removed'))");
        DB::statement('ALTER TABLE membership_plan_changes ADD CONSTRAINT membership_plan_changes_another_plan CHECK (from_plan_id <> to_plan_id)');
        DB::statement("CREATE UNIQUE INDEX membership_plan_changes_one_waiting ON membership_plan_changes (membership_id) WHERE state IN ('pending', 'scheduled')");
        DB::statement('CREATE INDEX membership_plan_changes_charge ON membership_plan_changes (charge_id) WHERE charge_id IS NOT NULL');
    }
};
