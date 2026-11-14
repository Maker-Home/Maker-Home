<?php

/*
 * The pricing part's records (docs/design.md PAY-17, PAY-65 to PAY-72, D95): the tax table and the
 * discount codes.
 *
 * The tax table is three tables. A tax class (`tax_classes`) is named by a key a treasurer chooses, is
 * taxed or not, and says on whose advice it was last set. Each kind of invoice line is put in a class by a
 * row of `line_kind_tax_classes`; a kind with no row, or with a row that names no class, is in no class
 * and is not taxed, so every kind starts untaxed (PAY-65). A class's taxes (`taxes`) are rates, each with
 * the tax's name, a whole count of millionths and the day it starts: a rate is never edited, a new one of
 * the same name takes over from its own day, and two names on one class are two taxes on one line.
 *
 * A discount code (`discount_codes`) takes an amount or a share off a line of one kind, or of any kind,
 * with its limits: one person or anyone, how many uses in all and for one person, from and until. Each
 * use is claimed in `discount_redemptions` by the order of a charge, and released where that order is
 * dropped or fails; what is used is the count of claims not released, never a stored number.
 *
 * Like every record table, none has a default but its key and public id, and their references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the five tables.
     */
    public function up(): void
    {
        Schema::create('tax_classes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('key')->unique();
            $table->text('name');
            $table->boolean('taxed');
            $table->text('advised_by')->nullable();
            $table->timestampsTz(6);
        });

        Schema::create('line_kind_tax_classes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('line_kind')->unique();
            $table->foreignId('tax_class_id')->nullable()->constrained('tax_classes');
            $table->timestampsTz(6);

            $table->index('tax_class_id');
        });

        Schema::create('taxes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('tax_class_id')->constrained('tax_classes');
            $table->text('name');
            $table->bigInteger('rate_millionths');
            $table->date('starts_on');
            $table->timestampsTz(6);

            $table->unique(['tax_class_id', 'name', 'starts_on']);
        });
        DB::statement('ALTER TABLE taxes ADD CONSTRAINT taxes_rate_in_bounds CHECK (rate_millionths >= 0 AND rate_millionths <= 1000000)');

        Schema::create('discount_codes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('code')->unique();
            $table->text('words');
            $table->text('line_kind')->nullable();
            $table->bigInteger('amount_off')->nullable();
            $table->text('amount_off_currency')->nullable();
            $table->bigInteger('share_off_millionths')->nullable();
            $table->foreignId('for_person_id')->nullable()->constrained('people');
            $table->integer('uses_allowed')->nullable();
            $table->integer('uses_per_person')->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->timestampsTz(6);

            $table->index('for_person_id');
        });
        DB::statement('ALTER TABLE discount_codes ADD CONSTRAINT discount_codes_one_way_off CHECK ((amount_off IS NULL) <> (share_off_millionths IS NULL) AND (amount_off IS NULL) = (amount_off_currency IS NULL))');
        DB::statement('ALTER TABLE discount_codes ADD CONSTRAINT discount_codes_off_in_bounds CHECK ((amount_off IS NULL OR amount_off > 0) AND (share_off_millionths IS NULL OR (share_off_millionths > 0 AND share_off_millionths <= 1000000)))');
        DB::statement('ALTER TABLE discount_codes ADD CONSTRAINT discount_codes_uses_in_bounds CHECK ((uses_allowed IS NULL OR uses_allowed >= 1) AND (uses_per_person IS NULL OR uses_per_person >= 1))');

        Schema::create('discount_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('discount_code_id')->constrained('discount_codes');
            $table->foreignId('person_id')->constrained('people');
            $table->text('order_reference');
            $table->timestampTz('released_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->unique(['discount_code_id', 'order_reference']);
            $table->index('person_id');
            $table->index('order_reference');
        });
    }
};
