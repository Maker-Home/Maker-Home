<?php

/*
 * The services part's records (docs/design.md SVC-1 to SVC-3): an extra service, the terms it is offered
 * on, and its numbered units.
 *
 * A service (`services`) has a name, who may take it, its grace past a paid term, the tax class its lines
 * are set apart in where that differs from its kind's, whether it is offered, and whether it hands out
 * numbered units, which is fixed when it is made. Each term it is offered on (`service_terms`) is one
 * length, monthly or yearly, with the price of one term of that length; a service has at most one row for
 * each length, and a term taken off is kept, marked as not offered, since a holding may name it. A unit
 * (`service_units`) has a number and where it is; it is retired and never removed. A number is its own
 * within a service among the units not retired, compared without regard to case.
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
     * Make the three tables.
     */
    public function up(): void
    {
        Schema::create('services', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->boolean('numbered');
            $table->text('taken_by');
            $table->bigInteger('grace_period_seconds');
            $table->text('tax_class_key')->nullable();
            $table->boolean('offered');
            $table->timestampsTz(6);
        });
        DB::statement('ALTER TABLE services ADD CONSTRAINT services_grace_not_below_nothing CHECK (grace_period_seconds >= 0)');

        Schema::create('service_terms', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('service_id')->constrained('services');
            $table->text('term');
            $table->bigInteger('price_amount');
            $table->text('price_currency');
            $table->boolean('offered');
            $table->timestampsTz(6);

            $table->unique(['service_id', 'term']);
        });
        DB::statement('ALTER TABLE service_terms ADD CONSTRAINT service_terms_price_not_below_nothing CHECK (price_amount >= 0)');

        Schema::create('service_units', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('service_id')->constrained('services');
            $table->text('number');
            $table->text('location');
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index('service_id');
        });
        DB::statement('CREATE UNIQUE INDEX service_units_number_own_within_service ON service_units (service_id, lower(number)) WHERE retired_at IS NULL');
    }
};
