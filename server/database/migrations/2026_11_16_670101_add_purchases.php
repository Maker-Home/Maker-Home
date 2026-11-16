<?php

/*
 * Purchases (docs/design.md PAY-2, MEM-4, EVT-3): what a person buys before any invoice exists, a seat at
 * an event or a membership, paid at a checkout or completed with nothing to pay. Only completing it makes
 * its person, its invoice and its records.
 *
 * A purchase is a record, audited, with a public id and the fingerprint of its secret, which alone is
 * kept. It names no person's details: the buyer where one is on record, who started it, what it buys
 * from with that thing's name as it was, how many seats, keyed digests of the email typed and of the
 * caller's address (for the bounds on open purchases, never the values), whether the card entered is
 * saved, its total and when it stops being payable. Its lines are as they were priced. What completing it
 * made is one row each. Where it stands is worked out, never stored.
 *
 * What was typed (a name, an email, the details a type keeps, each signature with its moment) is working
 * state under the keyring, in `purchase_details`, deleted on completion and purged by age.
 *
 * A checkout may pay one purchase, and then names no payer until it is paid; a charge, likewise, names no
 * payer until its purchase is placed. No column has a default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the tables, and let a checkout and a charge be for a purchase with no payer yet.
     */
    public function up(): void
    {
        Schema::create('purchases', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('type');
            $table->text('secret_fingerprint')->unique();
            $table->foreignId('buyer_person_id')->nullable()->constrained('people');
            $table->foreignId('started_by_person_id')->nullable()->constrained('people');
            $table->text('subject_type');
            $table->text('subject_reference');
            $table->text('subject_name');
            $table->integer('quantity');
            $table->text('email_digest')->nullable();
            $table->text('address_digest');
            $table->foreignId('discount_code_id')->nullable()->constrained('discount_codes');
            $table->boolean('saves_method');
            $table->text('currency');
            $table->bigInteger('total_amount');
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('completed_at', 6)->nullable();
            $table->timestampTz('canceled_at', 6)->nullable();
            $table->text('unfulfilled_reason')->nullable();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices');
            $table->timestampsTz(6);

            $table->index('email_digest');
            $table->index('address_digest');
            $table->index(['subject_type', 'subject_reference']);
            $table->index('buyer_person_id');
            $table->index('started_by_person_id');
        });
        DB::statement("ALTER TABLE purchases ADD CONSTRAINT purchases_type CHECK (type IN ('eventRegistration', 'membership'))");
        DB::statement("ALTER TABLE purchases ADD CONSTRAINT purchases_subject_type CHECK (subject_type IN ('event', 'plan'))");
        DB::statement('ALTER TABLE purchases ADD CONSTRAINT purchases_quantity CHECK (quantity BETWEEN 1 AND 25)');
        DB::statement("ALTER TABLE purchases ADD CONSTRAINT purchases_currency_code CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE purchases ADD CONSTRAINT purchases_total CHECK (total_amount >= 0)');
        DB::statement('ALTER TABLE purchases ADD CONSTRAINT purchases_one_end CHECK (completed_at IS NULL OR canceled_at IS NULL)');

        Schema::create('purchase_lines', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('purchase_id')->constrained('purchases');
            $table->integer('position');
            $table->text('type');
            $table->text('for_reference');
            $table->text('words');
            $table->bigInteger('list_amount');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->text('tax_class_key')->nullable();
            $table->jsonb('adjustments');
            $table->jsonb('taxes');
            $table->timestampsTz(6);

            $table->unique(['purchase_id', 'position']);
        });
        DB::statement('ALTER TABLE purchase_lines ADD CONSTRAINT purchase_lines_term_together CHECK ((starts_on IS NULL) = (ends_on IS NULL))');

        Schema::create('purchase_made', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('purchase_id')->constrained('purchases');
            $table->integer('position');
            $table->text('type');
            $table->text('made_reference');
            $table->timestampsTz(6);

            $table->unique(['purchase_id', 'position']);
        });
        DB::statement("ALTER TABLE purchase_made ADD CONSTRAINT purchase_made_type CHECK (type IN ('invoice', 'eventRegistration', 'membership'))");

        Schema::create('purchase_details', function (Blueprint $table): void {
            $table->foreignId('purchase_id')->primary()->constrained('purchases');
            $table->text('encrypted_details');
            $table->timestampTz('written_at', 6);
        });

        DB::statement('ALTER TABLE checkouts ADD COLUMN purchase_id bigint NULL REFERENCES purchases (id)');
        DB::statement('CREATE INDEX checkouts_purchase_id_index ON checkouts (purchase_id)');
        DB::statement('ALTER TABLE checkouts ALTER COLUMN person_id DROP NOT NULL');
        DB::statement('ALTER TABLE checkouts DROP CONSTRAINT checkouts_purpose');
        DB::statement("ALTER TABLE checkouts ADD CONSTRAINT checkouts_purpose CHECK (purpose IN ('invoices', 'savedMethod', 'purchase'))");
        DB::statement("ALTER TABLE checkouts ADD CONSTRAINT checkouts_purchase_named CHECK ((purpose = 'purchase') = (purchase_id IS NOT NULL))");
        DB::statement("ALTER TABLE checkouts ADD CONSTRAINT checkouts_payer_named CHECK (person_id IS NOT NULL OR purpose = 'purchase')");

        DB::statement('ALTER TABLE charges ALTER COLUMN person_id DROP NOT NULL');
    }
};
