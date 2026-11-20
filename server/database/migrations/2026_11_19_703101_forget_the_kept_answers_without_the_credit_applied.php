<?php

/*
 * A purchase, a take's preview, a holding's renewal, a change of plan's preview and an event walk-in code's
 * read answer what of the payer's credit comes off and what is due, `creditApplied` and `amountDue`
 * (docs/design.md PAY-32), and paying an older invoice with the saved method answers the credit spent beside
 * the charge, which may be none, so the answers kept for a repeat of every operation whose answer carries one
 * of them, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['acceptWaitlistOffer', 'assignItem', 'completePurchase', 'confirmUnitEmpty', 'payInvoiceWithSavedMethod', 'renewRecurringItem', 'setRecurringItemBiller', 'signPurchaseAgreement', 'startEventPurchase', 'startItemPurchase', 'startMembershipPurchase', 'takeItem'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
