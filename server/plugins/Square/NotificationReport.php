<?php

declare(strict_types=1);

namespace Plugins\Square;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PluginNonsense;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Support\Refusal;
use Square\Types\Payment as SquarePayment;

/**
 * What a proven notification of Square's reports, in the system's own terms (docs/design.md INT-16,
 * section 8.2). It reports only what is about a payment this plugin's own application made:
 * `payment.created` and `payment.updated` for such a payment are a charge, under the system's reference
 * it carries where Square kept it whole; `refund.created` and `refund.updated` a refund of one, and
 * `dispute.created` and `dispute.state.updated` a dispute of one, opened, won or lost as its state says,
 * each told by the payment it names, which processing reads from Square once
 * ({@see paymentNamed()}); `card.automatically_updated` and `card.updated` a card on file this
 * application saved that Square changed, and `card.disabled` and `card.forgotten` one taken off file,
 * told by the mark the plugin gave the card ({@see SquareTerms::cardMark()}).
 *
 * What is about a payment another application took, such as the register's, its refunds and its
 * disputes, is read in by the read of outside payments, which carries what was given back of a sale, and
 * is reported here as nothing; so is a card saved there, a payout, read by the read of settlements, and
 * anything else.
 *
 * A notification of one of those types whose object cannot be read as the plugin's API version gives it, such
 * as a payment that names no application, a state Square does not document or a field it renamed, is
 * refused, so the call waits to be replayed once the version is put right, and is never marked as done.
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
     * The payment a refund or a dispute names, which processing reads to tell whose it is; null for any
     * other notification, and for one that names none.
     *
     * @param  SquareNotification  $notification  The notification, proven.
     */
    public static function paymentNamed(SquareNotification $notification): ?string
    {
        $object = $notification->object;

        return match (true) {
            in_array($notification->type, self::REFUND, true) && $notification->objectType === 'refund' => SquareTerms::text($object, 'payment_id'),
            in_array($notification->type, self::DISPUTE, true) && $notification->objectType === 'dispute' => SquareTerms::text(SquareTerms::part($object, 'disputed_payment'), 'payment_id'),
            default => null,
        };
    }

    /**
     * The report a notification makes.
     *
     * @param  SquareNotification  $notification  The notification, proven.
     * @param  ?string  $applicationId  This plugin's application, in the settings.
     * @param  ?SquarePayment  $named  The payment a refund or a dispute names, as Square's SDK reads it
     *                                 now; null where Square has none by that id, or the notification
     *                                 names none.
     * @return PaymentReport|Refusal|string The report; a refusal with code `unavailable` for an object that
     *                                      cannot be read; what was done instead, in words that carry
     *                                      nothing of it.
     */
    public function of(SquareNotification $notification, ?string $applicationId, ?SquarePayment $named = null): PaymentReport|Refusal|string
    {
        $object = $notification->object;
        $at = SquareTerms::time($object['updated_at'] ?? null) ?? SquareTerms::time($object['created_at'] ?? null) ?? $notification->createdAt;
        $id = SquareTerms::text($object, 'id');
        $outside = 'Square\'s '.$notification->type.' is about a payment taken outside the member system, which the read of outside payments reads in.';
        try {
            if (in_array($notification->type, self::PAYMENT, true) && $notification->objectType === 'payment' && $id !== null) {
                if (SquareTerms::text(SquareTerms::part($object, 'application_details'), 'application_id') === null) {
                    return self::unreadable($notification);
                }
                if (! SquareTerms::ownPayment($object, $applicationId)) {
                    return $outside;
                }
                $outcome = SquareTerms::paymentOutcome(SquareTerms::text($object, 'status'));
                $amount = SquareTerms::money($object['amount_money'] ?? null);
                if ($outcome === null || $amount === null) {
                    return self::unreadable($notification);
                }
                $reason = $outcome === PaymentOutcome::Failed ? SquareTerms::paymentReason($object) : null;

                return new PaymentReport(PaymentReportType::Charge, $id, $at, SquareTerms::ownReference($object, $applicationId), null, $outcome, $reason, $amount);
            }
            if (in_array($notification->type, self::REFUND, true) && $notification->objectType === 'refund' && $id !== null) {
                $payment = self::paymentNamed($notification);
                $outcome = SquareTerms::refundOutcome(SquareTerms::text($object, 'status'));
                $amount = SquareTerms::money($object['amount_money'] ?? null);
                if ($payment === null || $outcome === null || $amount === null) {
                    return self::unreadable($notification);
                }
                if ($named === null || ! SquareTerms::ownPayment($named, $applicationId)) {
                    return $outside;
                }
                $reason = $outcome === PaymentOutcome::Failed ? SquareTerms::refundReason($object) : null;

                return new PaymentReport(PaymentReportType::Refund, $id, $at, null, $payment, $outcome, $reason, $amount);
            }
            if (in_array($notification->type, self::DISPUTE, true) && $notification->objectType === 'dispute' && $id !== null) {
                $payment = self::paymentNamed($notification);
                $status = SquareTerms::disputeStatus(SquareTerms::text($object, 'state'));
                if ($payment === null || $status === null) {
                    return self::unreadable($notification);
                }
                if ($named === null || ! SquareTerms::ownPayment($named, $applicationId)) {
                    return $outside;
                }

                return new PaymentReport(PaymentReportType::Dispute, $id, $at, null, $payment, null, null, SquareTerms::money($object['amount_money'] ?? null), null, $status);
            }
            if ($notification->objectType === 'card' && $id !== null && in_array($notification->type, [...self::CARD_UPDATED, ...self::CARD_REMOVED], true)) {
                if (! SquareTerms::ownCard($object, $applicationId)) {
                    return 'Square\'s '.$notification->type.' is about a card the member system did not save, so nothing was done.';
                }
                $method = SquareTerms::method($object);
                if (in_array($notification->type, self::CARD_REMOVED, true)) {
                    return new PaymentReport(PaymentReportType::MethodRemoved, $method->token, $at);
                }

                return new PaymentReport(PaymentReportType::MethodUpdated, $method->token, $at, method: $method);
            }
        } catch (PluginNonsense) {
            return self::unreadable($notification);
        }

        return str_starts_with($notification->type, 'payout.')
            ? 'Square\'s '.$notification->type.' needs nothing done: payouts are read by the read of settlements.'
            : 'Square\'s '.$notification->type.' needs nothing done.';
    }

    /**
     * The refusal of a notification whose object cannot be read as the plugin's API version gives it.
     *
     * @param  SquareNotification  $notification  The notification.
     */
    private static function unreadable(SquareNotification $notification): Refusal
    {
        return new Refusal(
            RefusalCode::Unavailable,
            'Square\'s '.$notification->type.' does not carry its object as the plugin\'s API version gives it. Check that the webhook subscription is of that version, then replay the call.',
            'The notification\'s object is not of the form the plugin\'s API version documents.',
        );
    }
}
