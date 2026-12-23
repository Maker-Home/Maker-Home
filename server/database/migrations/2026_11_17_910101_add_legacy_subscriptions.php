<?php

/*
 * The subscriptions a payment company runs itself for a membership, what it reports of them, and the
 * payments it reports that match no member (`docs/requirements/payments.md`, PAY-52 to PAY-57, PAY-59, INT-16):
 * `legacy_subscriptions`, `legacy_subscription_reports` and `held_payments`, three record tables.
 *
 * A legacy subscription names its plugin, the payment company's own id for it once a notice has given
 * one, the payer's email address at the company, the person and the membership it pays for, the amount
 * and interval it was made with by the import or an admin, how it was linked, and, once either happens,
 * when the member moved to a saved method and when it ended. The company's id is unique within its
 * plugin. Whether it is active, and the amount and interval last seen, are worked out when asked, never
 * stored (P6). While it is neither moved nor ended, it holds the membership's renewal here.
 *
 * A report is kept as written, once: by its plugin, its subscription's id at the company, its type, the
 * payment, the company's status and the refund it names, which a unique index holds. It keeps what the
 * report says in the system's own terms, never the call's body, and the company's own time it happened.
 *
 * A held payment is a payment the company took that matches no member here: the plugin, the
 * subscription's and the payment's ids at the company, the amount, when it was taken, the payer's email
 * address, why it is held, and, once an admin assigns it or it is given back, the membership and the
 * ledger's payment it became, or when it went back. One payment is held once.
 *
 * Like every record table, none has a default but its key and public id, and no reference acts on
 * anything (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the three tables.
     */
    public function up(): void
    {
        Schema::create('legacy_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('company_reference')->nullable();
            $table->text('payer_email')->nullable();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('membership_id')->constrained('memberships');
            $table->bigInteger('amount')->nullable();
            $table->text('currency')->nullable();
            $table->integer('interval_months')->nullable();
            $table->text('linked_by');
            $table->timestampTz('moved_at', 6)->nullable();
            $table->timestampTz('ended_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->unique(['plugin_id', 'company_reference']);
            $table->index(['membership_id', 'id']);
            $table->index('person_id');
        });
        DB::statement('CREATE INDEX legacy_subscriptions_payer_email ON legacy_subscriptions (lower(payer_email))');
        DB::statement("ALTER TABLE legacy_subscriptions ADD CONSTRAINT legacy_subscriptions_linked_by CHECK (linked_by IN ('import', 'email', 'admin'))");
        DB::statement("ALTER TABLE legacy_subscriptions ADD CONSTRAINT legacy_subscriptions_amount CHECK ((amount IS NULL) = (currency IS NULL) AND (amount IS NULL OR amount >= 0) AND (currency IS NULL OR currency ~ '^[A-Z]{3}$'))");
        DB::statement('ALTER TABLE legacy_subscriptions ADD CONSTRAINT legacy_subscriptions_interval CHECK (interval_months IS NULL OR interval_months BETWEEN 1 AND 120)');

        Schema::create('legacy_subscription_reports', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('subscription_reference');
            $table->text('type');
            $table->text('payment_reference')->nullable();
            $table->text('company_status')->nullable();
            $table->text('refund_reference')->nullable();
            $table->bigInteger('amount')->nullable();
            $table->text('currency')->nullable();
            $table->integer('interval_months')->nullable();
            $table->timestampTz('reported_at', 6);
            $table->timestampsTz(6);

            $table->index(['plugin_id', 'subscription_reference', 'reported_at']);
        });
        DB::statement("CREATE UNIQUE INDEX legacy_subscription_reports_once ON legacy_subscription_reports (plugin_id, subscription_reference, type, coalesce(payment_reference, ''), coalesce(company_status, ''), coalesce(refund_reference, ''))");
        DB::statement("ALTER TABLE legacy_subscription_reports ADD CONSTRAINT legacy_subscription_reports_type CHECK (type IN ('paymentReceived', 'paymentFailed', 'ended', 'refunded', 'other'))");
        DB::statement("ALTER TABLE legacy_subscription_reports ADD CONSTRAINT legacy_subscription_reports_amount CHECK ((amount IS NULL) = (currency IS NULL) AND (amount IS NULL OR amount >= 0) AND (currency IS NULL OR currency ~ '^[A-Z]{3}$'))");
        DB::statement('ALTER TABLE legacy_subscription_reports ADD CONSTRAINT legacy_subscription_reports_interval CHECK (interval_months IS NULL OR interval_months BETWEEN 1 AND 120)');

        Schema::create('held_payments', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('subscription_reference');
            $table->text('payment_reference');
            $table->bigInteger('amount');
            $table->text('currency');
            $table->timestampTz('received_at', 6);
            $table->text('payer_email')->nullable();
            $table->text('reason');
            $table->foreignId('assigned_membership_id')->nullable()->constrained('memberships');
            $table->foreignId('assigned_payment_id')->nullable()->constrained('payments');
            $table->timestampTz('given_back_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->unique(['plugin_id', 'payment_reference']);
            $table->index('assigned_membership_id');
            $table->index('assigned_payment_id');
        });
        DB::statement("ALTER TABLE held_payments ADD CONSTRAINT held_payments_reason CHECK (reason IN ('matchesNobody', 'matchesSeveral', 'noMembershipInForce', 'otherCurrency'))");
        DB::statement("ALTER TABLE held_payments ADD CONSTRAINT held_payments_amount CHECK (amount > 0 AND currency ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE held_payments ADD CONSTRAINT held_payments_assignment CHECK ((assigned_membership_id IS NULL) = (assigned_payment_id IS NULL))');
        DB::statement('ALTER TABLE held_payments ADD CONSTRAINT held_payments_once CHECK (assigned_payment_id IS NULL OR given_back_at IS NULL)');
    }
};
