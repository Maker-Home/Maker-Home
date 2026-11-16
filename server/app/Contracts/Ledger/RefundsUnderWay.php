<?php

declare(strict_types=1);

namespace App\Contracts\Ledger;

use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Services\Ledger\Ledger;

/**
 * What refunds on their way at a payment company hold, which the ledger's writer asks before it voids a line
 * or releases a credit (docs/design.md PAY-5, PAY-10): a refund confirmed and not yet settled may still go
 * back, so the money it holds is neither given back again as credit nor let go to be spent. The part that
 * orders refunds answers it, under the payer's ledger lock that its own writes take ({@see Ledger::payerLock()}).
 */
interface RefundsUnderWay
{
    /**
     * What refunds confirmed and not yet settled hold of a line, of any payment, in minor units.
     *
     * @param  InvoiceLine  $line  The line.
     */
    public function heldOf(InvoiceLine $line): int;

    /**
     * What refunds confirmed and not yet settled hold of the credit a payment left, in minor units.
     *
     * @param  Payment  $payment  The payment.
     */
    public function creditHeldOf(Payment $payment): int;
}
