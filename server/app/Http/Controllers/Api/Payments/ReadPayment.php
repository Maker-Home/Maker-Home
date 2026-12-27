<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Http\Requests\Payments\ReadPaymentRequest;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Payment;
use App\Services\Includes\IncludeReader;
use App\Services\PaymentReports\PaymentResources;
use App\Support\Api\Caller;

/**
 * Read one payment (PAY-5, PAY-10, PAY-11, PAY-13, PAY-16): who paid, how much, the receipt's facts, what its
 * refunds gave back and what it left as credit, what may be refunded of it now, the charge that took it, the
 * dispute of that charge, and each order to refund it that is not settled yet. The payer reads their own, and the adults on their household's account read it too; who
 * else may is the permission function's (PRM-15). A person under 18 on the account reads none of it (PRM-15).
 *
 * A caller names in `include` what to give beside it (API-25): each line it paid and each refund of it, each the
 * first page of its own list, which goes on from the page's `nextCursor`. The answer then carries `included`, `includable` and `includeWaiting`; without `include` the
 * payment alone is answered.
 */
final readonly class ReadPayment
{
    /**
     * @param  PaymentResources  $resources  The payment as answered.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private PaymentResources $resources,
        private IncludeReader $includes,
    ) {}

    /**
     * The payment.
     *
     * @param  ReadPaymentRequest  $request  The includes named, and the caller.
     * @param  Payment  $paymentId  The payment the path named.
     */
    public function __invoke(ReadPaymentRequest $request, Payment $paymentId): LedgerPayment
    {
        $answer = $this->resources->read($paymentId);

        return $request->sentInclude() ? $answer->withIncluded($this->includes->read(Caller::of($request), $paymentId, $paymentId->publicId(), $request->includes())) : $answer;
    }
}
