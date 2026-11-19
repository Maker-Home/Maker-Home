<?php

/*
 * The integration key that confirmed a payout of credit (docs/design.md PAY-41, API-22): a key given the
 * permission to pay out credit confirms a payout, and the payout records the key as who confirmed it.
 * `confirmed_by_person_id` may now be null, and the ledger table gains `confirmed_by_integration_key_id`,
 * written once when the payout is added and never changed: the table's guard against change is left as
 * it is, so only the person's column moves in a merge. A payout is always confirmed by someone, so a check
 * holds that exactly one of the two is set. Every row on file keeps its person and names no key. No
 * foreign key acts (R51). Safe to run again.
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
        DB::statement('ALTER TABLE credit_payouts ALTER COLUMN confirmed_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('credit_payouts', 'confirmed_by_integration_key_id')) {
            Schema::table('credit_payouts', function (Blueprint $table): void {
                $table->foreignId('confirmed_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('confirmed_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE credit_payouts DROP CONSTRAINT IF EXISTS credit_payouts_one_confirmed_by');
        DB::statement('ALTER TABLE credit_payouts ADD CONSTRAINT credit_payouts_one_confirmed_by CHECK ((confirmed_by_person_id IS NULL) <> (confirmed_by_integration_key_id IS NULL))');
    }
};
