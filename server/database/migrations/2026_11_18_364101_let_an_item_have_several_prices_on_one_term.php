<?php

/*
 * An item may have several prices on one term, at different amounts (docs/design.md SVC-1, PAY-18). The
 * one price for each term an item had gives way to one price for each term and amount, and at most one
 * with no amount on a term, which the database holds: the unique index on the item and the term is
 * dropped, and one on the item, the term and the amount, with no amount counted as one value, takes its
 * place. No row moves: every item had at most one price on a term.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Swap the unique index.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE item_prices DROP CONSTRAINT item_prices_item_id_term_unique');
        DB::statement('ALTER TABLE item_prices ADD CONSTRAINT item_prices_item_id_term_amount_unique UNIQUE NULLS NOT DISTINCT (item_id, term, price_amount)');
    }
};
