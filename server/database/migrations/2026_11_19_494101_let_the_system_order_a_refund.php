<?php

/*
 * A refund the system orders and confirms itself names no person (docs/design.md PAY-10, EVT-8): the
 * refund of a registration that an event's cancel reaches, where no person canceled the event.
 * `refund_orders.ordered_by_person_id` may now be null, for an order nobody made, and the check
 * `refund_orders_confirmed` is made again: an order awaits its confirmation exactly while it has no moment
 * of confirming, one that waits names no confirmer, and a confirmed order names its confirmer unless nobody
 * ordered it. Every order on file was ordered and confirmed by a person and stays as it is. Safe to run
 * again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Let the orderer be null, and hold the confirmer to the new check.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE refund_orders ALTER COLUMN ordered_by_person_id DROP NOT NULL');
        DB::statement('ALTER TABLE refund_orders DROP CONSTRAINT IF EXISTS refund_orders_confirmed');
        DB::statement("ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_confirmed CHECK ((state = 'awaitingConfirmation') = (confirmed_at IS NULL) AND (confirmed_at IS NOT NULL OR confirmed_by_person_id IS NULL) AND (confirmed_at IS NULL OR confirmed_by_person_id IS NOT NULL OR ordered_by_person_id IS NULL))");
    }
};
