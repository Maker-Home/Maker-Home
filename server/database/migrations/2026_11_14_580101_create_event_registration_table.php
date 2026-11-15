<?php

/*
 * Registrations for events (docs/design.md EVT-3, EVT-6, EVT-7, AGE-6; proposals N1, N2, N4 and N7 of the
 * plan): a person registered for an event, by themselves, by their guardian or by an admin.
 *
 * A registration (`event_registrations`) names its event, its person and who registered them, the price
 * they were given for the seat and whether it was the member's or the nonmember's, the invoice its seat is
 * on, and, for one an admin made, why and whether it was given at no charge. Three moments are facts: when
 * it was made, when it was confirmed, and when it was canceled, with who canceled it, why, and the refund
 * the cancel ordered. Where it stands is worked out from those moments, and how many seats an event has
 * taken is counted from the registrations not canceled; neither is stored (P6).
 *
 * A person holds one registration not canceled for an event, which a unique index over the live rows
 * holds, so two calls at once never give one person two seats.
 *
 * Like every record table, it has no default but its key and public id, and its references act on nothing
 * (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the record table and its index of live registrations.
     */
    public function up(): void
    {
        Schema::create('event_registrations', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_id')->constrained('events');
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('registered_by_person_id')->constrained('people');
            $table->text('price_for');
            $table->bigInteger('price_amount');
            $table->text('price_currency');
            $table->foreignId('invoice_id')->nullable()->constrained('invoices');
            $table->boolean('without_charge');
            $table->text('reason')->nullable();
            $table->timestampTz('confirmed_at', 6)->nullable();
            $table->timestampTz('canceled_at', 6)->nullable();
            $table->foreignId('canceled_by_person_id')->nullable()->constrained('people');
            $table->text('cancel_reason')->nullable();
            $table->foreignId('refund_order_id')->nullable()->constrained('refund_orders');
            $table->timestampsTz(6);

            $table->index('event_id');
            $table->index('person_id');
            $table->index('registered_by_person_id');
            $table->index('invoice_id');
        });
        DB::statement('CREATE UNIQUE INDEX event_registrations_one_live ON event_registrations (event_id, person_id) WHERE canceled_at IS NULL');
        DB::statement("ALTER TABLE event_registrations ADD CONSTRAINT event_registrations_price_currency CHECK (price_currency ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE event_registrations ADD CONSTRAINT event_registrations_price CHECK (price_amount >= 0)');
    }
};
