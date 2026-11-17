<?php

/*
 * Shadow billing's table (docs/design.md MIG-15): what this system would have charged for a term of a
 * membership that the import source still bills, written while nothing is charged here.
 *
 * A shadow charge (`shadow_charges`, a working table, D226) is one membership and the first day of one of
 * its terms, which is the day that term fell due: who would have paid it, the plan it would have been
 * billed at, and the amount before tax, the tax and the total as priced on that day, with their currency.
 * It is written once: the pair of the membership and the day is unique, so a second run writes nothing.
 * How it compares with what the source charged is worked out when asked and never kept here (P6).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('shadow_charges', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->date('on_day');
            $table->foreignId('membership_id')->constrained('memberships');
            $table->foreignId('payer_person_id')->constrained('people');
            $table->foreignId('plan_id')->constrained('plans');
            $table->text('currency');
            $table->bigInteger('before_tax');
            $table->bigInteger('tax');
            $table->bigInteger('total');
            $table->timestampTz('written_at', 6);

            $table->unique(['membership_id', 'on_day']);
            $table->index(['on_day', 'id']);
            $table->index('payer_person_id');
        });
    }
};
