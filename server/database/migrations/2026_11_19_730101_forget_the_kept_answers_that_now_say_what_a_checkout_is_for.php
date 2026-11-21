<?php

/*
 * An invoice and a purchase answer what their checkout is for, `checkoutUse`, the column of the payment
 * settings it offers (docs/design.md PAY-4), so the answers kept for a repeat of each operation that keeps
 * one of those, which hold the shape of before, are forgotten, and Laravel's cache, which may hold an answer
 * of before, is emptied.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = [
        'acceptWaitlistOffer', 'adjustInvoice', 'completePurchase', 'raiseInvoice', 'signPurchaseAgreement',
        'startEventPurchase', 'startItemPurchase', 'startMembershipPurchase',
    ];

    /**
     * Forget the kept answers of the shape of before, and empty the cache.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
        DB::statement('DELETE FROM cache');
    }
};
