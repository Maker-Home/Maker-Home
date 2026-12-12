<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Http\Requests\Payments\SetPaymentProviderReferenceRequest;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Payment;
use App\Services\PaymentReports\PaymentResources;
use App\Services\PaymentReports\ProviderReferences;
use App\Support\Refusal;

/**
 * Give the payment company's own id for the charge of a payment the import brought (docs/design.md
 * PAY-10, PAY-50, D217): the admin's payment page sets it, copied from the company's dashboard, so a
 * payment that the old system took can be given back from here. The plugin named for the payment's
 * source reads that charge from the company first, and the id is kept only where the charge matches the
 * payment: taken and not voided, made before this system, of the payment's amount and currency, within a
 * day of it, and on the same card where both give its digits. Nothing the company answered is kept. The
 * same id again changes nothing, and another takes its place by the same checks, until a refund of the
 * payment is confirmed. It asks a recent reauthentication.
 */
final readonly class SetPaymentProviderReference
{
    /**
     * @param  ProviderReferences  $references  Holds the id to the payment and keeps it.
     * @param  PaymentResources  $resources  The payment as answered.
     */
    public function __construct(
        private ProviderReferences $references,
        private PaymentResources $resources,
    ) {}

    /**
     * Give it.
     *
     * @param  SetPaymentProviderReferenceRequest  $request  The id.
     * @param  Payment  $paymentId  The payment the path named.
     * @return LedgerPayment|Refusal A refusal with code `notRefundableHere` for a payment the import did not
     *                               bring, or whose source has no plugin that gives back a charge made
     *                               elsewhere; `pluginNotOffered` where that plugin cannot be asked now;
     *                               `chargeNotMatched` naming what does not match; `unavailable` where the
     *                               payment company cannot be asked now; `refundUnderWay` once a refund of
     *                               the payment is confirmed.
     */
    public function __invoke(SetPaymentProviderReferenceRequest $request, Payment $paymentId): LedgerPayment|Refusal
    {
        $set = $this->references->set($paymentId, $request->providerReference());
        if ($set instanceof Refusal) {
            return $set;
        }

        return $this->resources->read($paymentId);
    }
}
