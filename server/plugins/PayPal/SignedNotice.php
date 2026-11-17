<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PluginNonsense;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;

/**
 * One signed notification of PayPal's webhooks, read from its body (docs/design.md INT-16, section 8.2):
 * its id (`WH-...`), which is the same each time PayPal sends it and is the sender's id for the call
 * (R205); its event's type; the record it is about; and what it reports, in the system's terms.
 *
 * A capture's events (`PAYMENT.CAPTURE.COMPLETED`, `PENDING`, `DECLINED`, `DENIED`) report the charge,
 * found by the capture's id and by the system's reference PayPal kept in `custom_id`; a declined one's
 * reason is read from the bank's codes in the capture's processor response by the one mapping a declined
 * capture's answer is read by ({@see PayPalTranslation::declineReason()}), so the two never disagree, and
 * one that names no code asks for another method. A refund's
 * (`PAYMENT.CAPTURE.REFUNDED`, `REVERSED`, whose resource is the refund) report the refund, with its
 * capture found from the refund's `up` link; both are about the capture, so a charge's notifications
 * are worked in order. A dispute's (`CUSTOMER.DISPUTE.CREATED`, `UPDATED`, `RESOLVED`) report the dispute
 * and its charge, and where it stands: opened while PayPal has not resolved it, and once resolved, lost
 * where the payer was found for or the claim was accepted, won where the account was found for, the
 * payer withdrew, the claim was denied or PayPal paid the payer itself; a resolved dispute whose outcome
 * PayPal names otherwise is not of its documented shape. `VAULT.PAYMENT-TOKEN.DELETED` reports a saved
 * account removed. Every other event is
 * about itself and reports nothing. A notification whose resource is not of its documented shape
 * reports nothing either, and says so: the charge is still settled by reading it.
 */
final readonly class SignedNotice
{
    /** The capture's events that report a charge, by the outcome each gives. */
    private const array CHARGE_EVENTS = [
        'PAYMENT.CAPTURE.COMPLETED' => PaymentOutcome::Succeeded,
        'PAYMENT.CAPTURE.PENDING' => PaymentOutcome::Pending,
        'PAYMENT.CAPTURE.DECLINED' => PaymentOutcome::Failed,
        'PAYMENT.CAPTURE.DENIED' => PaymentOutcome::Failed,
    ];

    /** The events that report a refund. */
    private const array REFUND_EVENTS = ['PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.CAPTURE.REVERSED'];

    /** The events that report a dispute. */
    private const array DISPUTE_EVENTS = ['CUSTOMER.DISPUTE.CREATED', 'CUSTOMER.DISPUTE.UPDATED', 'CUSTOMER.DISPUTE.RESOLVED'];

    /** Where a resolved dispute stands, by PayPal's outcome code for it. */
    private const array DISPUTE_OUTCOMES = [
        'RESOLVED_BUYER_FAVOUR' => PaymentDisputeState::Lost,
        'ACCEPTED' => PaymentDisputeState::Lost,
        'RESOLVED_SELLER_FAVOUR' => PaymentDisputeState::Won,
        'CANCELED_BY_BUYER' => PaymentDisputeState::Won,
        'DENIED' => PaymentDisputeState::Won,
        'RESOLVED_WITH_PAYOUT' => PaymentDisputeState::Won,
    ];

    /** The event that reports a saved account removed. */
    private const string TOKEN_DELETED = 'VAULT.PAYMENT-TOKEN.DELETED';

    /**
     * @param  string  $eventId  PayPal's id for the notification.
     * @param  string  $type  Its event's type.
     * @param  string  $recordKey  The record it is about.
     * @param  ?PaymentReport  $report  What it reports; null for nothing.
     * @param  string  $summary  What it says, for the log, with nothing of the payer.
     */
    private function __construct(
        public string $eventId,
        public string $type,
        public string $recordKey,
        public ?PaymentReport $report,
        public string $summary,
    ) {}

    /**
     * Read a notification's body.
     *
     * @param  string  $body  The body, as it arrived.
     * @return self|string The notification; why it is not one, in words that carry nothing of it.
     */
    public static function read(#[\SensitiveParameter] string $body): self|string
    {
        try {
            $event = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 'The call is not JSON.';
        }
        if (! is_array($event)) {
            return 'The call is not one of PayPal\'s notifications.';
        }
        $id = $event['id'] ?? null;
        $type = $event['event_type'] ?? null;
        $resource = $event['resource'] ?? null;
        if (! is_string($id) || preg_match('/^WH-[A-Za-z0-9-]{1,100}$/', $id) !== 1 || ! is_string($type) || preg_match('/^[A-Z0-9._-]{1,100}$/', $type) !== 1 || ! is_array($resource)) {
            return 'The call is not one of PayPal\'s notifications.';
        }
        $at = PayPalValues::time($resource['update_time'] ?? null) ?? PayPalValues::time($resource['create_time'] ?? null) ?? PayPalValues::time($event['create_time'] ?? null);
        if ($at === null) {
            return 'The notification does not say when it happened.';
        }
        try {
            [$recordKey, $report] = self::reportOf($type, $resource, $at);
        } catch (PluginNonsense) {
            [$recordKey, $report] = [null, null];
            $type .= ' (not of its documented shape)';
        }

        return new self($id, $type, $recordKey ?? $id, $report, $report === null ? "PayPal's {$type} notification reports nothing to record." : "PayPal's {$type} notification reports a {$report->type->value}.");
    }

    /**
     * The record a notification is about, and what it reports.
     *
     * @param  string  $type  Its event's type.
     * @param  array<array-key, mixed>  $resource  Its resource.
     * @param  \DateTimeImmutable  $at  When it happened, by PayPal.
     * @return array{0: ?string, 1: ?PaymentReport}
     *
     * @throws PluginNonsense When the resource is not of its documented shape.
     */
    private static function reportOf(string $type, array $resource, \DateTimeImmutable $at): array
    {
        $id = PayPalValues::id($resource['id'] ?? null);
        if (isset(self::CHARGE_EVENTS[$type])) {
            if ($id === null) {
                throw new PluginNonsense('A capture\'s notification names its capture.');
            }
            $outcome = self::CHARGE_EVENTS[$type];

            return [$id, new PaymentReport(
                PaymentReportType::Charge,
                $id,
                $at,
                PayPalValues::reference($resource['custom_id'] ?? null),
                null,
                $outcome,
                match (true) {
                    $outcome !== PaymentOutcome::Failed => null,
                    $type === 'PAYMENT.CAPTURE.DENIED' => PaymentFailureReason::PayerMustAct,
                    // The resource is the capture, so its bank's codes are read as a capture's answer reads them.
                    default => PayPalTranslation::declineReason($resource),
                },
                PayPalValues::money($resource['amount'] ?? null),
            )];
        }
        if (in_array($type, self::REFUND_EVENTS, true)) {
            $capture = self::captureOfRefund($resource);
            if ($id === null || $capture === null) {
                throw new PluginNonsense('A refund\'s notification names the refund and its capture.');
            }
            [$outcome, $reason] = PayPalTranslation::refundOutcome($resource['status'] ?? null);

            return [$capture, new PaymentReport(
                PaymentReportType::Refund,
                $id,
                $at,
                PayPalValues::reference($resource['custom_id'] ?? null),
                $capture,
                $outcome,
                $reason,
                PayPalValues::money($resource['amount'] ?? null),
            )];
        }
        if (in_array($type, self::DISPUTE_EVENTS, true)) {
            $dispute = PayPalValues::id($resource['dispute_id'] ?? null);
            $transactions = $resource['disputed_transactions'] ?? null;
            $first = is_array($transactions) && is_array($transactions[0] ?? null) ? $transactions[0] : [];
            $charge = PayPalValues::id($first['seller_transaction_id'] ?? null);
            if ($dispute === null || $charge === null) {
                throw new PluginNonsense('A dispute\'s notification names the dispute and its charge.');
            }

            return [$dispute, new PaymentReport(PaymentReportType::Dispute, $dispute, $at, null, $charge, null, null, PayPalValues::money($resource['dispute_amount'] ?? null), null, self::disputeStatus($type, $resource))];
        }
        if ($type === self::TOKEN_DELETED) {
            if ($id === null) {
                throw new PluginNonsense('A saved account\'s notification names it.');
            }

            return [$id, new PaymentReport(PaymentReportType::MethodRemoved, $id, $at)];
        }

        return [null, null];
    }

    /**
     * Where a dispute stands: opened until PayPal resolves it, then won or lost by its outcome.
     *
     * @param  string  $type  The event's type.
     * @param  array<array-key, mixed>  $dispute  The dispute.
     *
     * @throws PluginNonsense When it is resolved with an outcome PayPal's documentation does not give.
     */
    private static function disputeStatus(string $type, array $dispute): PaymentDisputeState
    {
        if ($type !== 'CUSTOMER.DISPUTE.RESOLVED' && ($dispute['status'] ?? null) !== 'RESOLVED') {
            return PaymentDisputeState::Opened;
        }
        $outcome = $dispute['dispute_outcome'] ?? null;
        $code = is_array($outcome) ? ($outcome['outcome_code'] ?? null) : null;
        if (! is_string($code) || ! isset(self::DISPUTE_OUTCOMES[$code])) {
            throw new PluginNonsense('A resolved dispute\'s notification names an outcome PayPal documents.');
        }

        return self::DISPUTE_OUTCOMES[$code];
    }

    /**
     * The capture a refund gives back from, by the refund's `up` link to it.
     *
     * @param  array<array-key, mixed>  $refund  The refund.
     */
    private static function captureOfRefund(array $refund): ?string
    {
        $links = $refund['links'] ?? null;
        foreach (is_array($links) ? $links : [] as $link) {
            if (is_array($link) && ($link['rel'] ?? null) === 'up' && is_string($link['href'] ?? null)
                && preg_match('#/v2/payments/captures/([A-Za-z0-9-]{1,100})$#', $link['href'], $parts) === 1) {
                return $parts[1];
            }
        }

        return null;
    }
}
