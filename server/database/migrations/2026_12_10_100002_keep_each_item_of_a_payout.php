<?php

/*
 * Each item of a payout (docs/design.md INT-18): the table of the charges a payout carried becomes the table
 * of its items, `payout_items`, a record table. An item is a payment, refund, dispute, dispute given back, fee
 * or other change (`type`), by the payment company's own id, with what it moved the payout by (`amount`) and
 * what the company kept of it (`fee`), each in minor units of the payout's currency. A plugin that reads no
 * items names the charges alone: each is a payment with no amount and no fee, which is what every row already
 * read is, so the type is set so for them as the column is added and the default goes at once. An item is
 * once in a payout by its type and id.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Rename the table and its constraints, and add the type, the amount and the fee.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE payout_charges RENAME TO payout_items');
        DB::statement('ALTER SEQUENCE payout_charges_id_seq RENAME TO payout_items_id_seq');
        DB::statement('ALTER TABLE payout_items RENAME CONSTRAINT payout_charges_position_from_nothing TO payout_items_position_from_nothing');
        DB::statement('ALTER TABLE payout_items RENAME CONSTRAINT payout_charges_company_reference_length TO payout_items_company_reference_length');
        DB::statement("ALTER TABLE payout_items ADD COLUMN type text NOT NULL DEFAULT 'payment'");
        DB::statement('ALTER TABLE payout_items ALTER COLUMN type DROP DEFAULT');
        DB::statement('ALTER TABLE payout_items ADD COLUMN amount bigint NULL');
        DB::statement('ALTER TABLE payout_items ADD COLUMN fee bigint NULL');
        DB::statement("ALTER TABLE payout_items ADD CONSTRAINT payout_items_type_known CHECK (type IN ('payment', 'refund', 'dispute', 'disputeReversal', 'fee', 'adjustment'))");
        DB::statement('ALTER TABLE payout_items ADD CONSTRAINT payout_items_amount_and_fee_together CHECK ((amount IS NULL) = (fee IS NULL))');
        DB::statement('ALTER TABLE payout_items DROP CONSTRAINT payout_charges_payout_id_company_reference_unique');
        DB::statement('ALTER TABLE payout_items ADD CONSTRAINT payout_items_payout_id_type_company_reference_unique UNIQUE (payout_id, type, company_reference)');
        foreach (DB::select("SELECT indexname FROM pg_indexes WHERE tablename = 'payout_items' AND indexname LIKE 'payout_charges%'") as $index) {
            $name = (string) $index->indexname;
            DB::statement('ALTER INDEX '.$name.' RENAME TO '.str_replace('payout_charges', 'payout_items', $name));
        }
        foreach (DB::select("SELECT conname FROM pg_constraint WHERE conrelid = 'payout_items'::regclass AND conname LIKE 'payout_charges%'") as $constraint) {
            $name = (string) $constraint->conname;
            DB::statement('ALTER TABLE payout_items RENAME CONSTRAINT '.$name.' TO '.str_replace('payout_charges', 'payout_items', $name));
        }
    }
};
