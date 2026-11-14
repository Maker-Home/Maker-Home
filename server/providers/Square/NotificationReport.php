<?php

declare(strict_types=1);

namespace Providers\Square;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\ProviderNonsense;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportKind;

/**
 * What a proven notification of Square's reports, in the system's own terms (docs/design.md INT-16,
 * section 8.2): `payment.created` and `payment.updated` for a payment of this provider's own application
 * are a charge, under the system's reference it carries where Square kept it whole; `refund.created` and
 * `refund.updated` a refund of a payment; `dispute.created` and `dispute.state.updated` a dispute of one,
 * opened, won or lost as its state says; `card.automatically_updated`
 * and `card.updated` a card on file Square changed, and `card.disabled` and `card.forgotten` one taken off
 * file. A payment another application took, such as the register's, is read in by the read of outside
 * payments and is not reported here; nor is a payout, read by the read of settlements, nor anything else.
 */
final readonly class NotificationReport
{
    /** The notifications of a charge. */
    private const array PAYMENT = ['payment.created', 'payment.updated'];

    /** The notifications of a refund. */
    private const array REFUND = ['refund.created', 'refund.updated'];

    /** The notifications of a dispute. */
    private const array DISPUTE = ['dispute.created', 'dispute.state.updated'];

    /** The notifications of a card Square changed. */
    private const array CARD_UPDATED = ['card.automatically_updated', 'card.updated'];

    /** The notifications of a card taken off file. */
    private const array CARD_REMOVED = ['card.disabled', 'card.forgotten'];

    /**
     * The report a notification makes.
     *
     * @param  SquareNotification  $notification  The notification, proven.
     * @param  ?string  $applicationId  This provider's application, in the settings.
     * @return PaymentReport|string The report; what was done instead, in words that carry nothing of it.
     */
    public function of(SquareNotification $notification, ?string $applicationId): PaymentReport|string
    {
        $object = $notification->object;
        $at = SquareTerms::time($object['updated_at'] ?? null) ?? SquareTerms::time($object['created_at'] ?? null) ?? $notification->createdAt;
        $id = SquareTerms::text($object, 'id');
        try {
            if (in_array($notification->type, self::PAYMENT, true) && $notification->objectType === 'payment' && $id !== null) {
                if (! SquareTerms::ownPayment($object, $applicationId)) {
                    return 'Square\'s '.$notification->type.' is of a payment taken outside the member system, which the read of outside payments reads in.';
                }
                $outcome = SquareTerms::paymentOutcome(SquareTerms::text($object, 'status'));
                $amount = SquareTerms::money($object['amount_money'] ?? null);
                if ($outcome === null || $amount === null) {
                    return 'Square\'s '.$notification->type.' does not say where its payment stands and what it is for, so nothing was done.';
                }
                $reason = $outcome === PaymentOutcome::Failed ? SquareTerms::paymentReason($object) : null;

                return new PaymentReport(PaymentReportKind::Charge, $id, $at, SquareTerms::ownReference($object, $applicationId), null, $outcome, $reason, $amount);
            }
            if (in_array($notification->type, self::REFUND, true) && $notification->objectType === 'refund' && $id !== null) {
                $payment = SquareTerms::text($object, 'payment_id');
                $outcome = SquareTerms::refundOutcome(SquareTerms::text($object, 'status'));
                $amount = SquareTerms::money($object['amount_money'] ?? null);
                if ($payment === null || $outcome === null || $amount === null) {
                    return 'Square\'s '.$notification->type.' does not name its payment, where it stands and what it gives back, so nothing was done.';
                }
                $reason = $outcome === PaymentOutcome::Failed ? SquareTerms::refundReason($object) : null;

                return new PaymentReport(PaymentReportKind::Refund, $id, $at, null, $payment, $outcome, $reason, $amount);
            }
            if (in_array($notification->type, self::DISPUTE, true) && $notification->objectType === 'dispute' && $id !== null) {
                $payment = SquareTerms::text(SquareTerms::part($object, 'disputed_payment'), 'payment_id');
                $status = SquareTerms::disputeStatus(SquareTerms::text($object, 'state'));
                if ($payment === null || $status === null) {
                    return 'Square\'s '.$notification->type.' does not name the payment disputed and a state Square documents, so nothing was done.';
                }

                return new PaymentReport(PaymentReportKind::Dispute, $id, $at, null, $payment, null, null, SquareTerms::money($object['amount_money'] ?? null), null, $status);
            }
            if ($notification->objectType === 'card' && $id !== null && in_array($notification->type, [...self::CARD_UPDATED, ...self::CARD_REMOVED], true)) {
                $method = SquareTerms::method($object);
                if (in_array($notification->type, self::CARD_REMOVED, true)) {
                    return new PaymentReport(PaymentReportKind::MethodRemoved, $method->token, $at);
                }

                return new PaymentReport(PaymentReportKind::MethodUpdated, $method->token, $at, method: $method);
            }
        } catch (ProviderNonsense) {
            return 'Square\'s '.$notification->type.' does not carry its object in the form Square documents, so nothing was done.';
        }

        return str_starts_with($notification->type, 'payout.')
            ? 'Square\'s '.$notification->type.' needs nothing done: payouts are read by the read of settlements.'
            : 'Square\'s '.$notification->type.' needs nothing done.';
    }
}
