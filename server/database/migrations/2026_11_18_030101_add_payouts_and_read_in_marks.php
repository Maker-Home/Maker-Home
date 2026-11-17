<?php

/*
 * The payouts read from the payment companies (docs/design.md PAY-14, PAY-51, SEC-45): each payout,
 * `payouts`, and the charges it carried, `payout_charges`, both records, and how far each read has come,
 * `read_in_marks`, working state (D226).
 *
 * A payout is what one payment plugin reported as paid out: the company's own id for it, when it was paid
 * out, its currency, and what the charges it carried came to (gross), what it took back of earlier ones
 * (returned), the fees the company kept, any other adjustment, and what it paid out (net), each in minor
 * units. Net is the gross, less what was returned and the fees, with the adjustments, and can be below
 * nothing. A payout is read once: the plugin and the company's id are unique together, and it never
 * changes. Each charge it carried is a row of its own, by the company's id for the charge, once in a payout.
 * Who wrote each, the system as the reading job, is the audit trail's. Like every record table, they have
 * no default but the key and the public id, and their references act on nothing (R51).
 *
 * A mark is the moment up to which one type of read of one plugin is read whole, so the next read goes on
 * from there; it is moved only forward, written without audit entries.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the tables of payouts, of their charges and of the marks.
     */
    public function up(): void
    {
        Schema::create('payouts', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('company_reference');
            $table->timestampTz('paid_out_at', 6);
            $table->text('currency');
            $table->bigInteger('gross');
            $table->bigInteger('returned');
            $table->bigInteger('fees');
            $table->bigInteger('adjustments');
            $table->bigInteger('net');
            $table->timestampsTz(6);

            $table->unique(['plugin_id', 'company_reference']);
            $table->index(['plugin_id', 'paid_out_at']);
        });
        DB::statement("ALTER TABLE payouts ADD CONSTRAINT payouts_currency_shape CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE payouts ADD CONSTRAINT payouts_amounts_not_below_nothing CHECK (gross >= 0 AND returned >= 0 AND fees >= 0)');
        DB::statement('ALTER TABLE payouts ADD CONSTRAINT payouts_net_adds_up CHECK (net = gross - returned - fees + adjustments)');
        DB::statement('ALTER TABLE payouts ADD CONSTRAINT payouts_company_reference_length CHECK (char_length(company_reference) BETWEEN 1 AND 200)');

        Schema::create('payout_charges', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('payout_id')->constrained('payouts');
            $table->integer('position');
            $table->text('company_reference');
            $table->timestampsTz(6);

            $table->unique(['payout_id', 'company_reference']);
            $table->unique(['payout_id', 'position']);
            $table->index('company_reference');
        });
        DB::statement('ALTER TABLE payout_charges ADD CONSTRAINT payout_charges_position_from_nothing CHECK (position >= 0)');
        DB::statement('ALTER TABLE payout_charges ADD CONSTRAINT payout_charges_company_reference_length CHECK (char_length(company_reference) BETWEEN 1 AND 200)');

        Schema::create('read_in_marks', function (Blueprint $table): void {
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('type');
            $table->timestampTz('read_until', 6);
            $table->timestampTz('updated_at', 6);

            $table->primary(['plugin_id', 'type']);
        });
    }
};
