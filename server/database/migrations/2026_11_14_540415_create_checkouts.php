<?php

/*
 * Checkouts (PAY-2, PAY-24, PAY-25, `docs/requirements/payments.md`; decisions 23 and 24 of the plan): a
 * payer's way to pay through a payment plugin's own fields or pages, begun at the plugin and completed
 * with what the payer's entry gave.
 *
 * A checkout is a record, audited, with a public id. It names its payer, the plugin, what it is for
 * (its purpose), the id of the charge it orders when it is completed (begun at the plugin under that id,
 * so the charge and the checkout share one reference), the amount, whether the method entered is saved
 * and whether it then replaces the saved one, the plugin's own id for it, and the fingerprint of its
 * secret, which alone is kept. A redirect's state and its two addresses are kept as given. What the
 * checkout guard's attempt is rebuilt from is kept beside them: the caller's address, the link it came
 * through and whether the payer paid while signed in. The payer's entry waits for the worker in
 * `encrypted_entry`, under the keyring, and is cleared once what it was given for is settled. A checkout
 * that only saves a method records its own outcome: the method saved, or why none was.
 *
 * Its lines are the invoice lines it pays, each with the part of it fixed at the start, written once.
 * No column has a default and no foreign key acts (R51).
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
        Schema::create('checkouts', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('purpose');
            $table->text('charge_reference')->unique();
            $table->bigInteger('amount');
            $table->text('currency');
            $table->text('description');
            $table->text('method_saving');
            $table->text('secret_fingerprint')->unique();
            $table->text('company_reference')->nullable();
            $table->text('return_state')->nullable()->unique();
            $table->text('return_address')->nullable();
            $table->text('cancel_address')->nullable();
            $table->timestampTz('expires_at', 6)->nullable();
            $table->text('attempt_address');
            $table->text('attempt_link')->nullable();
            $table->boolean('attempt_signed_in');
            $table->foreignId('started_by_person_id')->nullable()->constrained('people');
            $table->text('encrypted_entry')->nullable();
            $table->timestampTz('completed_at', 6)->nullable();
            $table->timestampTz('sent_at', 6)->nullable();
            $table->timestampTz('settled_at', 6)->nullable();
            $table->foreignId('saved_payment_method_id')->nullable()->constrained('payment_methods');
            $table->text('failure_reason')->nullable();
            $table->timestampsTz(6);

            $table->index('person_id');
            $table->index(['purpose', 'completed_at', 'settled_at']);
        });
        DB::statement("ALTER TABLE checkouts ADD CONSTRAINT checkouts_currency_code CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE checkouts ADD CONSTRAINT checkouts_amount CHECK (amount >= 0)');
        DB::statement("ALTER TABLE checkouts ADD CONSTRAINT checkouts_purpose CHECK (purpose IN ('invoices', 'savedMethod'))");
        DB::statement("ALTER TABLE checkouts ADD CONSTRAINT checkouts_method_saving CHECK (method_saving IN ('none', 'save', 'replace'))");
        DB::statement("ALTER TABLE checkouts ADD CONSTRAINT checkouts_saves_or_charges CHECK (amount > 0 OR method_saving <> 'none')");
        DB::statement('ALTER TABLE checkouts ADD CONSTRAINT checkouts_return_together CHECK ((return_state IS NULL) = (return_address IS NULL) AND (return_state IS NULL) = (cancel_address IS NULL))');
        DB::statement('ALTER TABLE checkouts ADD CONSTRAINT checkouts_settled_once_completed CHECK (settled_at IS NULL OR completed_at IS NOT NULL)');

        Schema::create('checkout_lines', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('checkout_id')->constrained('checkouts');
            $table->foreignId('invoice_line_id')->constrained('invoice_lines');
            $table->integer('position');
            $table->bigInteger('amount');
            $table->timestampsTz(6);

            $table->unique(['checkout_id', 'position']);
            $table->unique(['checkout_id', 'invoice_line_id']);
            $table->index('invoice_line_id');
        });
        DB::statement('ALTER TABLE checkout_lines ADD CONSTRAINT checkout_lines_above_nothing CHECK (amount > 0)');
    }
};
