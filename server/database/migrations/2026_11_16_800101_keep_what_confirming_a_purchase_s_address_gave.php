<?php

/*
 * What the press that confirms the address of a purchase of seats gave (docs/design.md EVT-4, D214,
 * SEC-32): `event_purchases.address_outcome`, null until the press, then `created` where nobody was on file
 * and the address became the sign-in address of the record the purchase made, `linked` where one record
 * was on file and the registrations are now that record's, or `notLinked` where more than one was, or the
 * buyer's address is no longer the one the purchase was made with. A second press answers it and does
 * nothing. No column keeps a default.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the outcome of the press, with the three values it may hold.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE event_purchases ADD COLUMN address_outcome text NULL');
        DB::statement("ALTER TABLE event_purchases ADD CONSTRAINT event_purchases_address_outcome_values CHECK (address_outcome IN ('created', 'linked', 'notLinked'))");
    }
};
