<?php

/*
 * Whether a refund order's money becomes credit the payer can spend where the refund fails (docs/design.md
 * EVT-7, PAY-10): true on an order a person's own cancel of a registration makes, since the money of such a
 * cancel stays with the payer as credit where it cannot go back to the method that paid; false on every other
 * order, and on every order there is already, whose failure leaves the money where it was.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the column, false on every order there is already, with no default after: the one writer of an
     * order names it on each.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE refund_orders ADD COLUMN credit_on_failure boolean NOT NULL DEFAULT false');
        DB::statement('ALTER TABLE refund_orders ALTER COLUMN credit_on_failure DROP DEFAULT');
    }
};
