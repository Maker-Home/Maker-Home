<?php

/*
 * The holdings of extra services (docs/design.md SVC-2, SVC-4, SVC-5, SVC-6, SVC-8, SVC-12, MIG-28): who
 * holds a service, who pays for it, the unit it hands out, the days paid for, and the confirming that a
 * unit was found empty.
 *
 * A holding (`service_holdings`) names its service, the term it is billed on, the unit it hands out where
 * the service has numbered units, the person who holds it and the person who pays for it, who bills it
 * (this system, or the store the import brings a holding from, until it is switched), the day its terms
 * are counted from, the day it began, and three moments that are facts: when ending it was asked for,
 * when its take was undone because its charge failed or was dropped, and when an admin assigned it, with
 * whether it was given without charge and why. Where it stands, active, in grace, expired or ended, is
 * derived from these and from its paid spans when asked, and is never stored (SVC-4, P6).
 *
 * A paid span (`service_holding_periods`) is the days one paid line, or a term given without charge, paid
 * for; it is only ever added. The confirming that a unit is empty (`unit_releases`) names the unit, the
 * holding that held it and the admin who confirmed it; it is only ever added, and once written the unit is
 * free. The working table `service_announcements` keeps which moment of a holding was announced, so each
 * is announced once (SVC-6).
 *
 * Like every record table, none has a default but its key and public id, and their references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the three record tables and the working table.
     */
    public function up(): void
    {
        Schema::create('service_holdings', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('service_id')->constrained('services');
            $table->foreignId('service_term_id')->constrained('service_terms');
            $table->foreignId('service_unit_id')->nullable()->constrained('service_units');
            $table->foreignId('holder_person_id')->constrained('people');
            $table->foreignId('payer_person_id')->constrained('people');
            $table->text('billed_by');
            $table->date('counted_from');
            $table->date('started_on');
            $table->timestampTz('ending_asked_at', 6)->nullable();
            $table->timestampTz('undone_at', 6)->nullable();
            $table->foreignId('assigned_by_person_id')->nullable()->constrained('people');
            $table->boolean('assigned_without_charge');
            $table->text('assignment_reason')->nullable();
            $table->timestampsTz(6);

            $table->index('service_id');
            $table->index('service_unit_id');
            $table->index('holder_person_id');
            $table->index('payer_person_id');
        });

        Schema::create('service_holding_periods', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('service_holding_id')->constrained('service_holdings');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->foreignId('invoice_line_id')->nullable()->unique()->constrained('invoice_lines');
            $table->timestampsTz(6);

            $table->index('service_holding_id');
        });

        Schema::create('unit_releases', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('service_unit_id')->constrained('service_units');
            $table->foreignId('service_holding_id')->unique()->constrained('service_holdings');
            $table->foreignId('confirmed_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('confirmed_at', 6);
            $table->timestampsTz(6);

            $table->index('service_unit_id');
        });

        Schema::create('service_announcements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_holding_id')->constrained('service_holdings');
            $table->text('moment');
            $table->date('paid_through')->nullable();
            $table->timestampTz('announced_at', 6);

            $table->unique(['service_holding_id', 'moment', 'paid_through'])->nullsNotDistinct();
        });
    }
};
