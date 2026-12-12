<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Http\Requests\Payments\ReleasePaymentCreditRequest;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Payment;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\PaymentReports\PaymentResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Release a payment kept as credit awaiting a decision, so its payer may spend it (docs/design.md PAY-41,
 * QUE-3). The treasurer's screen calls it from the item of the list of payments with no member, where a
 * payment could not be applied as it was ordered, when the money is to stay as credit rather than go back
 * to where it came from. The payment leaves the list, and the credit is spent at once on what the payer
 * already owes, the invoice due first first, and what is left of it on the next invoice. A payment with nothing awaiting is answered as it stands, and nothing is written. It takes an
 * `Idempotency-Key`, so a second press is answered with the first answer (API-4).
 * An integration key given the permission releases it too, and the release names the key (API-22); until
 * the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class ReleasePaymentCredit
{
    /**
     * @param  Ledger  $ledger  Writes the release.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the record keeps the key yet.
     * @param  PaymentResources  $resources  The payment as answered.
     */
    public function __construct(
        private Ledger $ledger,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private PaymentResources $resources,
    ) {}

    /**
     * Release it.
     *
     * @param  ReleasePaymentCreditRequest  $request  Why.
     * @param  Payment  $paymentId  The payment the path named.
     * @return LedgerPayment|Refusal A refusal with code `refundUnderWay` while a refund of the payment's
     *                               credit is on its way at the payment company; `noCredential` for a
     *                               caller who is neither a person on file nor a key; `unavailable` for a
     *                               key while the update that keeps it has not run.
     */
    public function __invoke(ReleasePaymentCreditRequest $request, Payment $paymentId): LedgerPayment|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'release payment credit', ['credit_releases.released_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $released = $this->ledger->releaseCredit($paymentId, $request->reason(), $by);
        if ($released instanceof Refusal) {
            return $released;
        }

        return $this->resources->read($paymentId);
    }
}
