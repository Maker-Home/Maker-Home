<?php

/*
 * A seat at an event bought as a purchase (docs/design.md EVT-4, EVT-6, R524): a nonmember's, a parent's
 * for a child, or a member's paying with another card. Each purchase of seats names its event in
 * `event_purchases`, a record, so the seats its open purchases hold are counted with the event's own and
 * never stored. A registration a purchase made names that purchase, and the moment the address its
 * confirmation went to was proven by the button in it. No column has a default and no foreign key acts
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
     * Make the table of a purchase's event, and give a registration its purchase and its proven address.
     */
    public function up(): void
    {
        Schema::create('event_purchases', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('purchase_id')->unique()->constrained('purchases');
            $table->foreignId('event_id')->constrained('events');
            $table->timestampsTz(6);

            $table->index('event_id');
        });

        DB::statement('ALTER TABLE event_registrations ADD COLUMN purchase_id bigint NULL REFERENCES purchases (id)');
        DB::statement('ALTER TABLE event_registrations ADD COLUMN address_confirmed_at timestamptz(6) NULL');
        DB::statement('CREATE INDEX event_registrations_purchase_id_index ON event_registrations (purchase_id)');
    }
};
