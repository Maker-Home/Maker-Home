<?php

declare(strict_types=1);

namespace App\Contracts\Ledger;

use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Services\Ledger\Ledger;

/**
 * What refunds on their way at a payment company hold, which the ledger's writer asks before it voids a line
 * or releases a credit, and its reader before it counts a credit to spend (docs/design.md PAY-5, PAY-10,
 * PAY-41): a refund confirmed and not yet settled may still go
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
    public function getHeld(InvoiceLine $line): int;

    /**
     * What refunds of one payment, confirmed and not yet settled, hold of a line, in minor units.
     *
     * @param  Payment  $payment  The payment.
     * @param  InvoiceLine  $line  The line.
     */
    public function getHeldForPayment(Payment $payment, InvoiceLine $line): int;

    /**
     * What refunds confirmed and not yet settled hold of the credit a payment left, in minor units: of
     * orders of the payment that name no credit.
     *
     * @param  Payment  $payment  The payment.
     */
    public function getCreditHeld(Payment $payment): int;

    /**
     * What refunds confirmed and not yet settled hold of each of some credits they name, as a move down made
     * now names the credit it left (PAY-41): not spent, not paid out and not counted as the payer's credit
     * while they stand.
     *
     * @param  list<int>  $creditKeys  The credits' row keys.
     * @return array<int, int> In minor units, by the credit's row key; a credit nothing holds is left out.
     */
    public function getCreditHeldByCredit(array $creditKeys): array;

    /**
     * Whether a refund that nobody ordered, of the credit a payment left, is under way or has gone back: the
     * refund the system orders at once of a payment that could not be applied (PAY-24), which the payer's
     * message names as being refunded. An order a person or an integration key made is not one.
     *
     * @param  Payment  $payment  The payment.
     */
    public function isCreditRefundedBySystem(Payment $payment): bool;
}
