<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Payment;
use App\Services\PaymentReports\PaymentResources;

/**
 * Read one payment (docs/design.md PAY-5, PAY-10, PAY-11, PAY-13, PAY-16): what it paid, with the
 * receipt's facts and each line's type, each refund of it and what it left as credit, what may be
 * refunded of it now, which an admin's refund form offers, the charge that took it, the dispute of that
 * charge, and each order to refund it that is not settled yet. The payer's receipt and the admin's
 * payment page read it when they open. The payer reads their own, and the adults on their household's
 * account read it too; who else may is the permission function's (PRM-15). A person under 18 on the
 * account reads none of it (D187).
 */
final readonly class ReadPayment
{
    /**
     * @param  PaymentResources  $resources  The payment as answered.
     */
    public function __construct(private PaymentResources $resources) {}

    /**
     * The payment.
     *
     * @param  Payment  $paymentId  The payment the path named.
     */
    public function __invoke(Payment $paymentId): LedgerPayment
    {
        return $this->resources->read($paymentId);
    }
}
