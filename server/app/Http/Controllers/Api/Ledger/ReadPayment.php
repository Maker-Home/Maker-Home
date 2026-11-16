<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Payment;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\CompanyReferences;
use App\Services\Purchases\Purchases;

/**
 * Read one payment (docs/design.md PAY-5, PAY-10, PAY-13): what it paid, with the receipt's facts, each
 * refund of it and what it left as credit. The payer reads their own, and the adults on their household's
 * account read it too; who else may is the permission function's (PRM-15). A person under 18 on the
 * account reads none of it (D187).
 */
final readonly class ReadPayment
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     * @param  Purchases  $purchases  The purchase a payment paid for.
     * @param  CompanyReferences  $references  The payment company's own id for the payment's charge.
     */
    public function __construct(private LedgerReader $reader, private Purchases $purchases, private CompanyReferences $references) {}

    /**
     * The payment.
     *
     * @param  Payment  $paymentId  The payment the path named.
     */
    public function __invoke(Payment $paymentId): LedgerPayment
    {
        return LedgerPayment::of($this->reader->paymentView($paymentId), $this->reader->personId($paymentId->recorded_by_person_id), $this->purchases->paidBy($paymentId), $this->references->of($paymentId));
    }
}
