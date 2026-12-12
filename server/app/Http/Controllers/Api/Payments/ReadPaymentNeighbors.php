<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Contracts\People\PersonRepository;
use App\Http\Requests\Payments\ReadPaymentNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Ledger\Payment;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerListVisibility;
use App\Support\Api\Caller;
use App\Support\Api\Neighbors;
use App\Support\Ledger\LedgerReferences;
use App\Support\Refusal;

/**
 * Read where a payment stands in the list of payments (docs/design.md ADM-1, PAY-5): the payments before and
 * after it under the list's own filter, the newest first, its place and the total, so that a payment's page
 * can step through the list it was opened from. Each neighbor is named by its short reference, as the list's
 * row names it. The list is worked out afresh and nothing is kept.
 *
 * It is read as the list is, from the one query both call ({@see LedgerReader::paymentNeighbors()}): under
 * the list's permission, and only to a caller the list is given, who sees the money and the name of every
 * payer ({@see PayerListVisibility}); any other is refused in the list's words and counted as the list counts
 * it. A payment whose payer the caller may not be given is refused before anything of the list is read,
 * as reading the payment refuses it and as an id that names nothing is (R129). A payer not on file keeps
 * every payment out. A payment the filter does not keep holds its place.
 */
final readonly class ReadPaymentNeighbors
{
    /**
     * @param  LedgerReader  $reader  The list.
     * @param  PersonRepository  $people  The payer asked for.
     * @param  PayerListVisibility  $visibility  Whether the caller may be given every payer's payments.
     */
    public function __construct(
        private LedgerReader $reader,
        private PersonRepository $people,
        private PayerListVisibility $visibility,
    ) {}

    /**
     * The payment's place.
     *
     * @param  ReadPaymentNeighborsRequest  $request  The list's filter.
     * @param  Payment  $paymentId  The payment the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a caller who may not see the
     *                               money and the name of every payer, or `secondFactorNeeded` where only
     *                               their roles would let them and those powers are not live.
     */
    public function __invoke(ReadPaymentNeighborsRequest $request, Payment $paymentId): ListNeighbors|Refusal
    {
        $refused = $this->visibility->refusal(Caller::of($request));
        if ($refused !== null) {
            return $refused;
        }
        $payer = null;
        $personId = $request->personId();
        if ($personId !== null) {
            $payer = $this->people->find($personId);
            if ($payer === null) {
                return ListNeighbors::of(Neighbors::none());
            }
        }
        $neighbors = $this->reader->paymentNeighbors($payer, $paymentId);

        return ListNeighbors::of($neighbors->map(static fn (Payment $payment): ListNeighbor => new ListNeighbor($payment->publicId(), LedgerReferences::of($payment->public_id))));
    }
}
