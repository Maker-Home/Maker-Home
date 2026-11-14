<?php

/*
 * Payments (docs/design.md PAY-1, PAY-3, PAY-9, PAY-16, PAY-46 to PAY-48, INT-13, MIG-14): the saved
 * payment methods, each a provider's token kept encrypted with the hints the provider gave; the charges,
 * each ordered in the transaction of whatever wanted the money and carried out afterwards by a worker,
 * with the lines of the ledger each pays; and the removals of a saved method at its provider, ordered and
 * carried out the same way. Every table is a record, audited, with a public id; no column has a default
 * and no foreign key acts by itself (R51).
 *
 * A method is live from the moment it is the payer's saved one until it is ended, and a payer has at most
 * one live method (PAY-46), which a partial unique index holds. A method handed over from another payment
 * company waits, not yet live, until its provider says it holds the new token. A charge is in one of six
 * states; a charge's lines name the lines of invoices it pays and what of each, in order. Nothing that
 * follows from the rows is stored: whether a method runs out before a renewal, and what a charge paid,
 * are read when asked. No card number, security code or bank account number is in any column (PAY-1).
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
        Schema::create('payment_methods', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('provider_id')->constrained('providers');
            $table->text('token');
            $table->text('kind');
            $table->text('brand')->nullable();
            $table->text('last_four')->nullable();
            $table->integer('expiry_month')->nullable();
            $table->integer('expiry_year')->nullable();
            $table->foreignId('handed_over_from_id')->nullable()->constrained('payment_methods');
            $table->timestampTz('saved_at', 6)->nullable();
            $table->timestampTz('ended_at', 6)->nullable();
            $table->text('end_reason')->nullable();
            $table->timestampsTz(6);

            $table->index('person_id');
            $table->index('provider_id');
        });
        DB::statement('CREATE UNIQUE INDEX payment_methods_one_live ON payment_methods (person_id) WHERE saved_at IS NOT NULL AND ended_at IS NULL');
        DB::statement('ALTER TABLE payment_methods ADD CONSTRAINT payment_methods_ended_why CHECK ((ended_at IS NULL) = (end_reason IS NULL))');
        DB::statement("ALTER TABLE payment_methods ADD CONSTRAINT payment_methods_last_four CHECK (last_four IS NULL OR last_four ~ '^[0-9]{4}$')");
        DB::statement('ALTER TABLE payment_methods ADD CONSTRAINT payment_methods_expiry CHECK ((expiry_month IS NULL) = (expiry_year IS NULL) AND (expiry_month IS NULL OR expiry_month BETWEEN 1 AND 12))');

        Schema::create('charges', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('provider_id')->constrained('providers');
            $table->foreignId('payment_method_id')->nullable()->constrained('payment_methods');
            $table->text('origin');
            $table->text('origin_key')->nullable()->unique();
            $table->text('state');
            $table->bigInteger('amount');
            $table->text('currency');
            $table->text('description');
            $table->boolean('payer_present');
            $table->foreignId('ordered_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('ordered_at', 6);
            $table->timestampTz('sent_at', 6)->nullable();
            $table->timestampTz('settled_at', 6)->nullable();
            $table->text('provider_reference')->nullable();
            $table->text('failure_reason')->nullable();
            $table->text('detail')->nullable();
            $table->timestampsTz(6);

            $table->index('person_id');
            $table->index(['state', 'sent_at']);
            $table->index('provider_id');
        });
        DB::statement("ALTER TABLE charges ADD CONSTRAINT charges_currency_code CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE charges ADD CONSTRAINT charges_above_nothing CHECK (amount > 0)');
        DB::statement("ALTER TABLE charges ADD CONSTRAINT charges_state CHECK (state IN ('ordered', 'sending', 'pending', 'succeeded', 'failed', 'dropped'))");
        DB::statement("ALTER TABLE charges ADD CONSTRAINT charges_failed_why CHECK ((state = 'failed') = (failure_reason IS NOT NULL))");

        Schema::create('charge_lines', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('charge_id')->constrained('charges');
            $table->foreignId('invoice_line_id')->constrained('invoice_lines');
            $table->integer('position');
            $table->bigInteger('amount');
            $table->timestampsTz(6);

            $table->unique(['charge_id', 'position']);
            $table->unique(['charge_id', 'invoice_line_id']);
            $table->index('invoice_line_id');
        });
        DB::statement('ALTER TABLE charge_lines ADD CONSTRAINT charge_lines_above_nothing CHECK (amount > 0)');

        Schema::create('method_removals', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('payment_method_id')->unique()->constrained('payment_methods');
            $table->text('state');
            $table->timestampTz('ordered_at', 6);
            $table->timestampTz('sent_at', 6)->nullable();
            $table->timestampTz('done_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['state', 'sent_at']);
        });
        DB::statement("ALTER TABLE method_removals ADD CONSTRAINT method_removals_state CHECK (state IN ('ordered', 'sending', 'done'))");
    }
};
