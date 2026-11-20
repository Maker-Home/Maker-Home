<?php

/*
 * The sales taken at a payment company outside the member system, such as at its own register, read in
 * (docs/design.md PAY-61 to PAY-63, PAY-18): each sale, `outside_sales`, and each part of one given back
 * later, `outside_sale_refunds`, both records, kept as they were written (P7).
 *
 * A sale is what one payment plugin reported as taken: the payment company's own id for it, unique with
 * the plugin, so a sale read twice is one row; when it was taken, and its day in the organization's time
 * zone; its currency, its amount, the tax the company collected and what of it was a donation, each in
 * minor units, the tax and the donation null where the company reports none; the company's name for where
 * it was taken; and the person it belongs to, where exactly one member matched the company's customer, and
 * otherwise nobody. It keeps no email address, no customer's id at the company and nothing of a card.
 *
 * A refund is what was given back of one sale since it was last read: its amount, the tax and the
 * donation given back with it, in the sale's currency, when it went back, and its day. A sale given back
 * in parts has a row for each part. Who wrote each, the system as the reading job, is the audit trail's.
 * Like every record table, they have no default but the key and the public id, and their references act
 * on nothing (R51). Nothing of either is a row of the ledger, pays an invoice or counts for a standing.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the tables of the sales and of what was given back of them.
     */
    public function up(): void
    {
        Schema::create('outside_sales', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('company_reference');
            $table->timestampTz('sold_at', 6);
            $table->date('sold_on');
            $table->text('currency');
            $table->bigInteger('amount');
            $table->bigInteger('tax')->nullable();
            $table->bigInteger('donation')->nullable();
            $table->text('place')->nullable();
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->timestampsTz(6);

            $table->unique(['plugin_id', 'company_reference']);
            $table->index('sold_on');
            $table->index('person_id');
        });
        DB::statement("ALTER TABLE outside_sales ADD CONSTRAINT outside_sales_currency_shape CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE outside_sales ADD CONSTRAINT outside_sales_amounts_in_bounds CHECK (amount >= 0 AND (tax IS NULL OR tax >= 0) AND (donation IS NULL OR (donation > 0 AND donation <= amount)))');
        DB::statement('ALTER TABLE outside_sales ADD CONSTRAINT outside_sales_company_reference_length CHECK (char_length(company_reference) BETWEEN 1 AND 200)');

        Schema::create('outside_sale_refunds', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('outside_sale_id')->constrained('outside_sales');
            $table->bigInteger('amount');
            $table->bigInteger('tax')->nullable();
            $table->bigInteger('donation')->nullable();
            $table->timestampTz('refunded_at', 6);
            $table->date('refunded_on');
            $table->timestampsTz(6);

            $table->index('outside_sale_id');
            $table->index('refunded_on');
        });
        DB::statement('ALTER TABLE outside_sale_refunds ADD CONSTRAINT outside_sale_refunds_amounts_in_bounds CHECK (amount >= 0 AND (tax IS NULL OR tax >= 0) AND (donation IS NULL OR donation >= 0) AND (amount > 0 OR tax > 0 OR donation > 0))');
    }
};
