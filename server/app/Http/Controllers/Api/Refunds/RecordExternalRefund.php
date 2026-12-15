<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Refunds;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Refunds\RecordExternalRefundRequest;
use App\Http\Resources\Ledger\LedgerRefund;
use App\Models\Ledger\Payment;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\Disputes;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Record by hand money of a payment that went back outside the system and that no report brought
 * (docs/design.md PAY-10, PAY-11, PAY-12): cash handed back, a refund made in the payment company's own
 * pages, or a chargeback taken at the bank, with the day it went back and the dispute it answers. An admin's
 * screen of a payment calls it. Where it names lines, as the treasurer's list does for a refund not made of
 * a canceled session, the amount comes off those lines and no other. Otherwise what the payment left as credit
 * is given back first, then what it paid of its lines, so a payment recorded twice by mistake is undone with
 * no credit left to spend; what neither can take is kept on the refund as not applied. It moves no paid-through day and changes what is owed on no line.
 * It is refused without an `Idempotency-Key`, so a second press records no second refund (API-4).
 *
 * An integration key given the permission records one too, and the refund records the key as who made it (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class RecordExternalRefund
{
    /**
     * @param  Ledger  $ledger  Records it.
     * @param  LedgerReader  $reader  Reads it back for the answer.
     * @param  Disputes  $disputes  The dispute it answers.
     * @param  ActedByCaller  $actors  Who records it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the record keeps the key yet.
     */
    public function __construct(
        private Ledger $ledger,
        private LedgerReader $reader,
        private Disputes $disputes,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordExternalRefundRequest  $request  How much, the day, why, the dispute and the lines.
     * @param  Payment  $paymentId  The payment the path named.
     * @return LedgerRefund|Refusal A refusal: `unavailable` for a key while the update that keeps it has not run; or one with code `currencyRefused` for an amount in another currency
     *                              than the payment's, `refundTooLarge` for more than the payment less what
     *                              its refunds gave back or more than is left of a line named, or
     *                              `unknownReference` for a dispute that is not of this payment or a line
     *                              it did not pay.
     *
     * @throws \LogicException When the refund just recorded is not among its payment's.
     */
    public function __invoke(RecordExternalRefundRequest $request, Payment $paymentId): LedgerRefund|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'record refunds made outside the system', ['refunds.made_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $disputeKey = null;
        $disputeId = $request->disputeId();
        if ($disputeId !== null) {
            $dispute = $this->disputes->find($disputeId);
            if ($dispute === null || $this->disputes->paymentOf($dispute)?->id !== $paymentId->id) {
                return new Refusal(RefusalCode::UnknownReference, 'That dispute is not one of this payment.', 'A refund names only a dispute of its own payment.', ['disputeId' => 'Not a dispute of this payment.']);
            }
            $disputeKey = $dispute->id;
        }
        $refund = $this->ledger->recordExternalRefund($paymentId, $request->amount(), $request->givenBackOn(), $request->reason(), $disputeKey, $by, $request->lines());
        if ($refund instanceof Refusal) {
            return $refund;
        }
        $view = $this->reader->paymentView($paymentId);
        foreach ($view->refunds as $made) {
            if ($made['refund']->id === $refund->id) {
                return LedgerRefund::of($made['refund'], $made['amount'], $paymentId->currency, $made['disputeId'], $view->payer->publicId());
            }
        }

        throw new \LogicException('A refund just recorded is one of its payment\'s.');
    }
}
