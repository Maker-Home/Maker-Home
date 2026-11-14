<?php

/*
 * The money ledger (docs/design.md PAY-5, PAY-12, PAY-19, PAY-41, PAY-42, PAY-68, PAY-69, P7): invoices
 * with their lines, each line's price changes and taxes, a void or a waiver of a line, payments and what
 * each paid, refunds and what each gave back, credits in a payer's favor, and a payout of credit made
 * outside the system, ordered and then confirmed. Every table is a record, audited, with a public id; no
 * column has a default and no foreign key acts by itself (R51).
 *
 * Rows are only ever added. A correction is a new row that names the row it corrects: an adjustment names
 * its line, a refund its payment, a confirmed payout its order. Nothing about money is stored that the rows
 * give (P6): whether an invoice is open, part paid, paid or void, what a payer owes, a credit's balance and
 * whether a line is overdue are each worked out from the rows when asked. The one change a row is ever
 * given is a merge of two people moving the column that names a person (MEM-14).
 *
 * An amount is a whole count of minor units. A line's amount is its price before tax, after its price
 * changes; a line below nothing gives back (a plan change's credit), and is spent on the invoice's other
 * lines as it is raised.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the tables and the checks that hold their rules.
     */
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('payer_person_id')->constrained('people');
            $table->text('kind');
            $table->text('origin_key')->nullable()->unique();
            $table->text('reason')->nullable();
            $table->text('currency');
            $table->timestampTz('raised_at', 6);
            $table->date('due_on');
            $table->boolean('blocks_registrations');
            $table->foreignId('raised_by_person_id')->nullable()->constrained('people');
            $table->boolean('brought_by_import');
            $table->timestampsTz(6);

            $table->index('payer_person_id');
        });
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoices_currency_code CHECK (currency ~ '^[A-Z]{3}$')");

        Schema::create('invoice_lines', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('invoice_id')->constrained('invoices');
            $table->integer('position');
            $table->text('kind');
            $table->text('for_record');
            $table->text('words');
            $table->bigInteger('amount');
            $table->date('term_starts_on')->nullable();
            $table->date('term_ends_on')->nullable();
            $table->timestampsTz(6);

            $table->unique(['invoice_id', 'position']);
            $table->index(['kind', 'for_record']);
        });
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_term_whole CHECK ((term_starts_on IS NULL) = (term_ends_on IS NULL) AND (term_ends_on IS NULL OR term_ends_on >= term_starts_on))');

        Schema::create('invoice_line_price_changes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('invoice_line_id')->constrained('invoice_lines');
            $table->integer('position');
            $table->bigInteger('amount');
            $table->text('reason');
            $table->text('rule');
            $table->timestampsTz(6);

            $table->unique(['invoice_line_id', 'position']);
        });

        Schema::create('invoice_line_taxes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('invoice_line_id')->constrained('invoice_lines');
            $table->integer('position');
            $table->text('name');
            $table->integer('rate_millionths');
            $table->bigInteger('amount');
            $table->timestampsTz(6);

            $table->unique(['invoice_line_id', 'position']);
        });
        DB::statement('ALTER TABLE invoice_line_taxes ADD CONSTRAINT invoice_line_taxes_rate_not_negative CHECK (rate_millionths >= 0)');

        Schema::create('invoice_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('invoice_line_id')->constrained('invoice_lines');
            $table->text('kind');
            $table->bigInteger('amount');
            $table->text('reason');
            $table->foreignId('made_by_person_id')->nullable()->constrained('people');
            $table->timestampsTz(6);

            $table->index('invoice_line_id');
        });
        DB::statement("ALTER TABLE invoice_adjustments ADD CONSTRAINT invoice_adjustments_kind_known CHECK (kind IN ('void', 'waive'))");
        DB::statement('ALTER TABLE invoice_adjustments ADD CONSTRAINT invoice_adjustments_amount_above_nothing CHECK (amount > 0)');

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('payer_person_id')->constrained('people');
            $table->text('method');
            $table->text('provider')->nullable();
            $table->text('reference')->unique();
            $table->bigInteger('amount');
            $table->text('currency');
            $table->date('received_on');
            $table->text('note')->nullable();
            $table->foreignId('recorded_by_person_id')->nullable()->constrained('people');
            $table->boolean('brought_by_import');
            $table->timestampsTz(6);

            $table->index('payer_person_id');
        });
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_amount_above_nothing CHECK (amount > 0)');
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_currency_code CHECK (currency ~ '^[A-Z]{3}$')");

        Schema::create('credits', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('payer_person_id')->constrained('people');
            $table->bigInteger('amount');
            $table->text('currency');
            $table->text('reason');
            $table->foreignId('from_payment_id')->nullable()->constrained('payments');
            $table->foreignId('from_line_id')->nullable()->constrained('invoice_lines');
            $table->boolean('awaiting_decision');
            $table->boolean('brought_by_import');
            $table->timestampsTz(6);

            $table->index('payer_person_id');
        });
        DB::statement('ALTER TABLE credits ADD CONSTRAINT credits_amount_above_nothing CHECK (amount > 0)');
        DB::statement("ALTER TABLE credits ADD CONSTRAINT credits_currency_code CHECK (currency ~ '^[A-Z]{3}$')");

        Schema::create('payment_allocations', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('invoice_line_id')->constrained('invoice_lines');
            $table->foreignId('payment_id')->nullable()->constrained('payments');
            $table->foreignId('credit_id')->nullable()->constrained('credits');
            $table->foreignId('from_line_id')->nullable()->constrained('invoice_lines');
            $table->bigInteger('amount');
            $table->timestampsTz(6);

            $table->index('invoice_line_id');
            $table->index('payment_id');
            $table->index('credit_id');
        });
        DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_one_source CHECK (num_nonnulls(payment_id, credit_id, from_line_id) = 1)');
        DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_amount_above_nothing CHECK (amount > 0)');

        Schema::create('refunds', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('payment_id')->constrained('payments');
            $table->text('reference')->unique();
            $table->text('reason');
            $table->foreignId('made_by_person_id')->nullable()->constrained('people');
            $table->timestampsTz(6);

            $table->index('payment_id');
        });

        Schema::create('refund_lines', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('refund_id')->constrained('refunds');
            $table->foreignId('invoice_line_id')->constrained('invoice_lines');
            $table->foreignId('invoice_line_tax_id')->nullable()->constrained('invoice_line_taxes');
            $table->bigInteger('amount');
            $table->timestampsTz(6);

            $table->index('refund_id');
            $table->index('invoice_line_id');
        });
        DB::statement('ALTER TABLE refund_lines ADD CONSTRAINT refund_lines_amount_above_nothing CHECK (amount > 0)');

        Schema::create('credit_payout_orders', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('payer_person_id')->constrained('people');
            $table->bigInteger('amount');
            $table->text('currency');
            $table->text('method');
            $table->text('note')->nullable();
            $table->foreignId('ordered_by_person_id')->constrained('people');
            $table->timestampsTz(6);

            $table->index('payer_person_id');
        });
        DB::statement('ALTER TABLE credit_payout_orders ADD CONSTRAINT credit_payout_orders_amount_above_nothing CHECK (amount > 0)');
        DB::statement("ALTER TABLE credit_payout_orders ADD CONSTRAINT credit_payout_orders_method_known CHECK (method IN ('cash', 'check', 'transfer'))");

        Schema::create('credit_payouts', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('credit_payout_order_id')->unique()->constrained('credit_payout_orders');
            $table->foreignId('confirmed_by_person_id')->constrained('people');
            $table->timestampsTz(6);
        });
    }
};
