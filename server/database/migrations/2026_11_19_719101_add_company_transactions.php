<?php

/*
 * The charges and refunds a payment company made, read in one by one (docs/design.md PAY-14), for a
 * company that reports no payout to tie them to: `company_transactions`, a record, kept as it was written
 * (P7).
 *
 * A row is what one payment plugin reported: the payment company's own id for it, unique with the plugin,
 * so a transaction read twice is one row; whether it was a charge or a refund; for a refund, the company's
 * id for the charge it gave back from where the company names one, and never for a charge; its currency
 * and its amount in minor units, above nothing; and when the company made it. It keeps no name, no email
 * address and nothing of a card or another payment method (P4). Who wrote it, the system as the reading
 * job, is the audit trail's. Like every record table, it has no default but the key and the public id,
 * and its reference acts on nothing (R51). Nothing of it is a row of the ledger, pays an invoice or counts
 * for a standing.
 *
 * A mark of `read_in_marks` also keeps `read_from`, the moment a read of that type of a plugin started
 * from, so the reading of the transactions starts again from an earlier day where the ledger comes to hold
 * an earlier payment. It is working state, as the mark is; a mark of a read that keeps none has none.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of the charges and refunds read in, and give a mark the moment its read started from.
     */
    public function up(): void
    {
        Schema::create('company_transactions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('company_reference');
            $table->text('type');
            $table->text('charge_company_reference')->nullable();
            $table->text('currency');
            $table->bigInteger('amount');
            $table->timestampTz('happened_at', 6);
            $table->timestampsTz(6);

            $table->unique(['plugin_id', 'company_reference']);
            $table->index(['plugin_id', 'happened_at']);
            $table->index(['plugin_id', 'charge_company_reference']);
        });
        DB::statement("ALTER TABLE company_transactions ADD CONSTRAINT company_transactions_type_shape CHECK (type IN ('charge', 'refund'))");
        DB::statement("ALTER TABLE company_transactions ADD CONSTRAINT company_transactions_charge_only_on_a_refund CHECK (charge_company_reference IS NULL OR (type = 'refund' AND char_length(charge_company_reference) BETWEEN 1 AND 200))");
        DB::statement("ALTER TABLE company_transactions ADD CONSTRAINT company_transactions_currency_shape CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE company_transactions ADD CONSTRAINT company_transactions_amount_above_nothing CHECK (amount > 0)');
        DB::statement('ALTER TABLE company_transactions ADD CONSTRAINT company_transactions_company_reference_length CHECK (char_length(company_reference) BETWEEN 1 AND 200)');
        Schema::table('read_in_marks', function (Blueprint $table): void {
            $table->timestampTz('read_from', 6)->nullable();
        });
    }
};
