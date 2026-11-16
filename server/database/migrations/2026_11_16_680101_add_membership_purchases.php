<?php

/*
 * Joining online (docs/design.md MEM-4): a purchase of a membership names the plan it joins, in a record
 * of its own, `membership_purchases`, written once when the purchase is opened. It holds nothing a person
 * typed: that is the purchase's working state. No column has a default and no foreign key acts (R51).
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
        Schema::create('membership_purchases', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('purchase_id')->unique()->constrained('purchases');
            $table->foreignId('plan_id')->constrained('plans');
            $table->timestampsTz(6);
        });
    }
};
