<?php

/*
 * A purchase answers where the money of one that could not be given is, `refund` (docs/design.md PAY-24), so
 * the answers kept for a repeat of every operation whose answer carries a purchase, which hold the shape of
 * before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['startMembershipPurchase', 'startItemPurchase', 'startEventPurchase', 'acceptWaitlistOffer', 'signPurchaseAgreement', 'completePurchase'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
