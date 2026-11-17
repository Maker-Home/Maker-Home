<?php

/*
 * An item of the Store bought with a card entered (docs/design.md POR-20, PAY-18, D307): the type of purchase
 * `donation` becomes `item`, whose subject is the item, so every purchase names its subject again, the three
 * columns of it together. What completing one may make is a recurring item, for a recurring price, in place
 * of a donation. No purchase of the type `donation` was ever made, since nothing opened one, so no row moves.
 *
 * item_purchases: a purchase of an item names the price it is bought at and the amount the giver chose
 * where the price has none, in a record of its own written once when the purchase is opened, as a
 * membership's purchase names its plan. It holds nothing a person typed. No column has a default and no
 * foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Change the types, name every subject, and make the table.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE purchases DROP CONSTRAINT purchases_subject_named');
        DB::statement('ALTER TABLE purchases DROP CONSTRAINT purchases_type');
        DB::statement("ALTER TABLE purchases ADD CONSTRAINT purchases_type CHECK (type IN ('eventRegistration', 'membership', 'item'))");
        DB::statement('ALTER TABLE purchases DROP CONSTRAINT purchases_subject_type');
        DB::statement("ALTER TABLE purchases ADD CONSTRAINT purchases_subject_type CHECK (subject_type IN ('event', 'plan', 'item'))");
        DB::statement('ALTER TABLE purchases ALTER COLUMN subject_type SET NOT NULL');
        DB::statement('ALTER TABLE purchases ALTER COLUMN subject_reference SET NOT NULL');
        DB::statement('ALTER TABLE purchases ALTER COLUMN subject_name SET NOT NULL');
        DB::statement('ALTER TABLE purchase_made DROP CONSTRAINT purchase_made_type');
        DB::statement("ALTER TABLE purchase_made ADD CONSTRAINT purchase_made_type CHECK (type IN ('invoice', 'eventRegistration', 'membership', 'recurringItem'))");

        Schema::create('item_purchases', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('purchase_id')->unique()->constrained('purchases');
            $table->foreignId('item_price_id')->constrained('item_prices');
            $table->bigInteger('amount')->nullable();
            $table->timestampsTz(6);
        });
        DB::statement('ALTER TABLE item_purchases ADD CONSTRAINT item_purchases_amount_above_nothing CHECK (amount IS NULL OR amount > 0)');
    }
};
