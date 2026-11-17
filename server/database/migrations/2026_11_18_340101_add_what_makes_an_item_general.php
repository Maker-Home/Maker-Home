<?php

/*
 * An item is paid once or recurring, and a donation or not (docs/design.md D307, POR-20, PAY-18). Four new
 * facts, each a column added, and no row moved.
 *
 * items.description: what the item is, in the organization's words; null for none. Every item made before
 * has none.
 * items.donation: whether the item is a donation, fixed when it is made. Every item made before is not one,
 * so the column is filled with false and then keeps no default, as no column of a record table does but its
 * key and public id (R51).
 * item_prices.price_amount: now null for a price whose amount the giver chooses, which only a donation's may
 * be. A term may now be `once`, paid once, which the column held as text already.
 * recurring_items.amount: the amount the giver chose for a recurring donation, in minor units of the
 * organization's currency and above nothing; null where the price has its own amount, which is then the
 * amount. Every recurring item made before has none.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the columns, and let a price's amount be none.
     */
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            $table->text('description')->nullable();
            $table->boolean('donation')->default(false);
        });
        DB::statement('ALTER TABLE items ALTER COLUMN donation DROP DEFAULT');

        DB::statement('ALTER TABLE item_prices ALTER COLUMN price_amount DROP NOT NULL');

        Schema::table('recurring_items', function (Blueprint $table): void {
            $table->bigInteger('amount')->nullable();
        });
        DB::statement('ALTER TABLE recurring_items ADD CONSTRAINT recurring_items_amount_above_nothing CHECK (amount IS NULL OR amount > 0)');
    }
};
