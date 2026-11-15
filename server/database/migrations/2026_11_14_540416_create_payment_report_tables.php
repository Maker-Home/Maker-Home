<?php

/*
 * What the payment companies report, and refunds (docs/design.md PAY-10, PAY-11, PAY-20, PAY-50, INT-16,
 * SEC-59): the orders to give money of a payment back, with what each gives back of each line; the
 * disputes a payment company reported, each a record of the charge it is about, with every report of
 * where it stands and the notes admins wrote; and the reports that matched no charge yet.
 *
 * A refund order is a record, audited, with a public id: the payment, its charge and the plugin that took
 * it, its payer, the amount, why, the admin who ordered it, the admin who confirmed it and when, and
 * where it stands at the payment company, carried out by a worker as a charge is. Whether an order nobody
 * confirmed has lapsed is worked out from when it was ordered, and never stored. Its lines are kept as
 * written. A dispute, naming its charge and its payer, is kept as written too: where it stands is its
 * newest report, by the payment company's own time, and one report kept twice is one row, which a unique
 * index holds. No column has a default and no foreign key acts (R51).
 *
 * The reports that matched no charge are working state (D154, INT-16): each in the system's own terms and
 * never the body of the call, and never a saved method's token, kept once by a fingerprint of what it
 * says, until a later run matches it.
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
        Schema::create('refund_orders', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('payment_id')->constrained('payments');
            $table->foreignId('charge_id')->constrained('charges');
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->foreignId('person_id')->constrained('people');
            $table->bigInteger('amount');
            $table->text('currency');
            $table->text('reason');
            $table->foreignId('ordered_by_person_id')->constrained('people');
            $table->timestampTz('ordered_at', 6);
            $table->text('state');
            $table->foreignId('confirmed_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('confirmed_at', 6)->nullable();
            $table->timestampTz('sent_at', 6)->nullable();
            $table->timestampTz('settled_at', 6)->nullable();
            $table->text('given_back_on')->nullable();
            $table->text('company_reference')->nullable();
            $table->text('failure_reason')->nullable();
            $table->text('detail')->nullable();
            $table->timestampsTz(6);

            $table->index('payment_id');
            $table->index('charge_id');
            $table->index('person_id');
            $table->index(['state', 'sent_at']);
            $table->index(['plugin_id', 'company_reference']);
        });
        DB::statement("ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_currency_code CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_above_nothing CHECK (amount > 0)');
        DB::statement("ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_state CHECK (state IN ('awaitingConfirmation', 'ordered', 'sending', 'pending', 'succeeded', 'failed'))");
        DB::statement("ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_failed_why CHECK ((state = 'failed') = (failure_reason IS NOT NULL))");
        DB::statement("ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_confirmed CHECK ((state = 'awaitingConfirmation') = (confirmed_at IS NULL) AND (confirmed_at IS NULL) = (confirmed_by_person_id IS NULL))");
        DB::statement("ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_given_back_on CHECK ((state = 'succeeded') = (given_back_on IS NOT NULL))");

        Schema::create('refund_order_lines', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('refund_order_id')->constrained('refund_orders');
            $table->foreignId('invoice_line_id')->constrained('invoice_lines');
            $table->integer('position');
            $table->bigInteger('amount');
            $table->timestampsTz(6);

            $table->unique(['refund_order_id', 'position']);
            $table->unique(['refund_order_id', 'invoice_line_id']);
            $table->index('invoice_line_id');
        });
        DB::statement('ALTER TABLE refund_order_lines ADD CONSTRAINT refund_order_lines_above_nothing CHECK (amount > 0)');

        Schema::create('disputes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('company_reference');
            $table->foreignId('charge_id')->constrained('charges');
            $table->foreignId('person_id')->constrained('people');
            $table->timestampsTz(6);

            $table->unique(['plugin_id', 'company_reference']);
            $table->index('charge_id');
            $table->index('person_id');
        });

        Schema::create('dispute_events', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('dispute_id')->constrained('disputes');
            $table->text('status');
            $table->timestampTz('happened_at', 6);
            $table->bigInteger('amount')->nullable();
            $table->text('currency')->nullable();
            $table->timestampsTz(6);

            $table->unique(['dispute_id', 'status', 'happened_at']);
        });
        DB::statement("ALTER TABLE dispute_events ADD CONSTRAINT dispute_events_status CHECK (status IN ('opened', 'won', 'lost'))");
        DB::statement('ALTER TABLE dispute_events ADD CONSTRAINT dispute_events_amount CHECK ((amount IS NULL) = (currency IS NULL) AND (amount IS NULL OR amount >= 0))');

        Schema::create('dispute_notes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('dispute_id')->constrained('disputes');
            $table->foreignId('written_by_person_id')->constrained('people');
            $table->text('words');
            $table->timestampsTz(6);

            $table->index('dispute_id');
        });

        Schema::create('unmatched_payment_reports', function (Blueprint $table): void {
            $table->id();
            $table->text('fingerprint')->unique();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('kind');
            $table->text('company_reference');
            $table->text('reference')->nullable();
            $table->text('charge_company_reference')->nullable();
            $table->text('outcome')->nullable();
            $table->text('failure_reason')->nullable();
            $table->bigInteger('amount')->nullable();
            $table->text('currency')->nullable();
            $table->text('dispute_status')->nullable();
            $table->timestampTz('happened_at', 6);
            $table->timestampTz('kept_at', 6);

            $table->index('kept_at');
        });
        DB::statement("ALTER TABLE unmatched_payment_reports ADD CONSTRAINT unmatched_payment_reports_no_method CHECK (kind IN ('charge', 'refund', 'dispute'))");
    }
};
