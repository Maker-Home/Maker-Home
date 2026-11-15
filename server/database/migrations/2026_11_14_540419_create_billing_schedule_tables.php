<?php

/*
 * The billing schedule's tables (docs/design.md PAY-6, PAY-20, PAY-33, MIG-27).
 *
 * A membership that renews by invoice (`invoice_renewals`, a record) is a row for each change of it: the
 * membership and whether it renews by invoice from then on. Rows are only added, and a membership's
 * newest row says how it renews; one with no row is charged to its payer's saved method. Who made the
 * change is the audit entry's.
 *
 * A billing run's row (`billing_run_rows`, a working table) is one payer asked about on one day and what
 * it led to: charged, invoiced, left out, and why. It is written again when the payer is asked again that
 * day, so a day holds one row a payer. What a charge came to is read from the charge, never kept here.
 *
 * A coming charge announced (`coming_charge_announcements`, a working table) is the claim that a yearly
 * renewal coming, or a saved method that runs out before a renewal, was announced for that renewal, so
 * each is announced once.
 *
 * Like every record table, the record has no default but its key and public id, and its reference acts
 * on nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the three tables.
     */
    public function up(): void
    {
        Schema::create('invoice_renewals', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('membership_id')->constrained('memberships');
            $table->boolean('renews_by_invoice');
            $table->timestampsTz(6);

            $table->index('membership_id');
        });

        Schema::create('billing_run_rows', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->date('on_day');
            $table->foreignId('payer_person_id')->constrained('people');
            $table->text('outcome');
            $table->text('invoice_id')->nullable();
            $table->text('charge_id')->nullable();
            $table->text('words');
            $table->timestampTz('written_at', 6);

            $table->unique(['on_day', 'payer_person_id']);
            $table->index('payer_person_id');
        });

        Schema::create('coming_charge_announcements', function (Blueprint $table): void {
            $table->id();
            $table->text('kind');
            $table->text('subject_id');
            $table->date('renews_on');
            $table->timestampTz('announced_at', 6);

            $table->unique(['kind', 'subject_id', 'renews_on']);
        });
    }
};
