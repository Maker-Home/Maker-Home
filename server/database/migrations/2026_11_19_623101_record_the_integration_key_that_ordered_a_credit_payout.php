<?php

/*
 * The integration key that ordered a payer's credit paid out (docs/design.md PAY-41, API-22): a key given
 * the permission to pay out credit orders a payout, and the order records the key as who ordered it.
 * `ordered_by_person_id` may now be null, and the ledger table gains `ordered_by_integration_key_id`,
 * written once when the order is added and never changed: the table's guard against change is left as it
 * is, so only the person's column moves in a merge. An order is always made by someone, so a check holds
 * that exactly one of the two is set. Every row on file keeps its person and names no key. No foreign key
 * acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, and hold that exactly one of them is set.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE credit_payout_orders ALTER COLUMN ordered_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('credit_payout_orders', 'ordered_by_integration_key_id')) {
            Schema::table('credit_payout_orders', function (Blueprint $table): void {
                $table->foreignId('ordered_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('ordered_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE credit_payout_orders DROP CONSTRAINT IF EXISTS credit_payout_orders_one_ordered_by');
        DB::statement('ALTER TABLE credit_payout_orders ADD CONSTRAINT credit_payout_orders_one_ordered_by CHECK ((ordered_by_person_id IS NULL) <> (ordered_by_integration_key_id IS NULL))');
    }
};
