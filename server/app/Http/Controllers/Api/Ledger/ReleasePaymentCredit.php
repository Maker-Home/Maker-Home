<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Ledger\ReleasePaymentCreditRequest;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Payment;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\CompanyReferences;
use App\Services\Purchases\Purchases;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Release a payment kept as credit awaiting a decision, so its payer may spend it (docs/design.md PAY-41,
 * QUE-3). The treasurer's screen calls it from the item of the queue of payments with no member, where a
 * payment could not be applied as it was ordered, when the money is to stay as credit rather than go back
 * to where it came from. The payment leaves the queue, and the next invoice the payer owes spends the
 * credit. A payment with nothing awaiting is answered as it stands, and nothing is written. It takes an
 * `Idempotency-Key`, so a second press is answered with the first answer (API-4).
 */
final readonly class ReleasePaymentCredit
{
    /**
     * @param  Ledger  $ledger  Writes the release.
     * @param  LedgerReader  $reader  Reads the payment back for the answer.
     * @param  PersonRecords  $people  The admin.
     * @param  Purchases  $purchases  The purchase a payment paid for.
     * @param  CompanyReferences  $references  The payment company's own id for the payment's charge.
     */
    public function __construct(
        private Ledger $ledger,
        private LedgerReader $reader,
        private PersonRecords $people,
        private Purchases $purchases,
        private CompanyReferences $references,
    ) {}

    /**
     * Release it.
     *
     * @param  ReleasePaymentCreditRequest  $request  Why.
     * @param  Payment  $paymentId  The payment the path named.
     * @return LedgerPayment|Refusal A refusal with code `refundUnderWay` while a refund of the payment's
     *                               credit is on its way at the payment company.
     *
     * @throws \LogicException When the caller names no person on file, which a permission for a person only
     *                         never lets through.
     */
    public function __invoke(ReleasePaymentCreditRequest $request, Payment $paymentId): LedgerPayment|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('money.credit.payOut is for a person only, and the caller is a person on file.');
        }
        $released = $this->ledger->releaseCredit($paymentId, $request->reason(), $by);
        if ($released instanceof Refusal) {
            return $released;
        }

        return LedgerPayment::of($this->reader->paymentView($paymentId), $this->reader->personId($paymentId->recorded_by_person_id), $this->purchases->paidBy($paymentId), $this->references->of($paymentId));
    }
}
