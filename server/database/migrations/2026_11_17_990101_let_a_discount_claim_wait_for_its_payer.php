<?php

/*
 * A purchase claims a discount code's use (docs/design.md PAY-17, R341, R622).
 *
 * discount_redemptions.person_id may be null: a purchase by a buyer not yet on record claims the code when
 * its charge is ordered, and the claim is given its payer in the transaction that completes the purchase.
 *
 * discount_redemptions.order_type holds one of the two types of order that claim a code, a purchase or a
 * member's registration for an event, or null for a claim written before claims named their type. No row
 * names another type.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Let the payer wait, and hold the type of the claiming order to its two values.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE discount_redemptions ALTER COLUMN person_id DROP NOT NULL');
        DB::statement("ALTER TABLE discount_redemptions ADD CONSTRAINT discount_redemptions_order_type_values CHECK (order_type IN ('purchase', 'eventRegistration'))");
    }
};
