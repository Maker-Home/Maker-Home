<?php

declare(strict_types=1);

namespace Providers\PayPal;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\Capabilities\ProviderNonsense;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodKind;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Memberships\Money;

/**
 * PayPal's words for a payment, a refund and a saved account, as its Orders v2, Payments v2 and Vault v3
 * references give them, turned into the system's own terms (docs/design.md section 8.2, PAY-21).
 *
 * A capture that is `COMPLETED` has succeeded, and so has one later refunded in whole or in part, since
 * the money was taken; `PENDING` is pending; `DECLINED` failed and may work later; `FAILED` is PayPal
 * failing on its side. A call PayPal turned down names an issue, and each issue that refuses a payment
 * maps to one reason: the payer must act where PayPal asks for the payer to be sent back to it, the
 * method never works where PayPal refused the payment for good, and try again later where only a limit
 * stood in the way; any other issue is PayPal's fault. A refund is read the same way.
 */
final class PayPalTranslation
{
    /** The issues on which the payer must act, at PayPal. */
    private const array PAYER_MUST_ACT = ['INSTRUMENT_DECLINED', 'PAYER_ACTION_REQUIRED', 'ORDER_NOT_APPROVED', 'PAYER_CANNOT_PAY', 'ORDER_EXPIRED', 'REDIRECT_PAYER_FOR_ALTERNATE_FUNDING'];

    /** The issues on which the payment will never be taken. */
    private const array NEVER_WORKS = ['TRANSACTION_REFUSED', 'COMPLIANCE_VIOLATION', 'PAYER_ACCOUNT_LOCKED_OR_CLOSED', 'PAYER_ACCOUNT_RESTRICTED'];

    /** The issues on which the same payment may be taken later. */
    private const array TRY_AGAIN_LATER = ['MAX_NUMBER_OF_PAYMENT_ATTEMPTS_EXCEEDED', 'TRANSACTION_LIMIT_EXCEEDED'];

    /** The issues on which a refund will never be made. */
    private const array REFUND_NEVER_WORKS = ['CAPTURE_FULLY_REFUNDED', 'REFUND_AMOUNT_EXCEEDED', 'REFUND_TIME_LIMIT_EXCEEDED', 'REFUND_NOT_ALLOWED', 'REFUND_CAPTURE_CURRENCY_MISMATCH', 'TRANSACTION_DISPUTED'];

    /** The issues on which a refund may be made later. */
    private const array REFUND_LATER = ['REFUND_FAILED_INSUFFICIENT_FUNDS', 'PENDING_CAPTURE'];

    /** The brand a saved account is shown under. */
    public const string BRAND = 'PayPal';

    /**
     * The first capture of an order's only purchase unit; null when it has none.
     *
     * @param  array<array-key, mixed>  $order  The order.
     * @return ?array<array-key, mixed>
     */
    public static function captureOf(array $order): ?array
    {
        $captures = self::payments($order)['captures'] ?? null;

        return is_array($captures) && is_array($captures[0] ?? null) ? $captures[0] : null;
    }

    /**
     * The refund of an order whose `custom_id` keeps a reference; null when there is none.
     *
     * @param  array<array-key, mixed>  $order  The order.
     * @param  string  $reference  The system's own id for the refund.
     * @return ?array<array-key, mixed>
     */
    public static function refundOf(array $order, string $reference): ?array
    {
        $refunds = self::payments($order)['refunds'] ?? null;
        foreach (is_array($refunds) ? $refunds : [] as $refund) {
            if (is_array($refund) && PayPalValues::reference($refund['custom_id'] ?? null) === $reference) {
                return $refund;
            }
        }

        return null;
    }

    /**
     * A capture as a charge.
     *
     * @param  array<array-key, mixed>  $capture  The capture.
     * @param  string  $reference  The system's own id for the charge.
     * @param  Money  $asked  What was asked, for a capture that names no amount.
     * @param  \DateTimeImmutable  $now  When, for a capture that names no time.
     *
     * @throws ProviderNonsense When the capture names another reference, or its values are not of their shapes.
     */
    public static function charge(array $capture, string $reference, Money $asked, \DateTimeImmutable $now): PaymentCharge
    {
        $kept = $capture['custom_id'] ?? null;
        if ($kept !== null && PayPalValues::reference($kept) !== $reference) {
            throw new ProviderNonsense('PayPal\'s capture keeps another reference than the charge asked about.');
        }
        $status = is_string($capture['status'] ?? null) ? $capture['status'] : '';
        [$outcome, $reason] = match ($status) {
            'COMPLETED', 'PARTIALLY_REFUNDED', 'REFUNDED' => [PaymentOutcome::Succeeded, null],
            'PENDING' => [PaymentOutcome::Pending, null],
            'DECLINED' => [PaymentOutcome::Failed, PaymentFailureReason::TryAgainLater],
            'FAILED' => [PaymentOutcome::Failed, PaymentFailureReason::ProviderFault],
            default => throw new ProviderNonsense('PayPal\'s capture has a status its documentation does not give.'),
        };
        $details = $capture['status_details'] ?? null;
        $why = is_array($details) && is_string($details['reason'] ?? null) && preg_match('/^[A-Z_]{1,60}$/', $details['reason']) === 1 ? ' '.$details['reason'] : '';

        return new PaymentCharge(
            $reference,
            PayPalValues::id($capture['id'] ?? null),
            $outcome,
            $reason,
            PayPalValues::money($capture['amount'] ?? null) ?? $asked,
            PayPalValues::time($capture['update_time'] ?? null) ?? PayPalValues::time($capture['create_time'] ?? null) ?? $now,
            true,
            $status.$why,
        );
    }

    /**
     * A charge PayPal turned down before anything was taken.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @param  ?string  $issue  The issue PayPal named.
     * @param  Money  $asked  What was asked.
     * @param  \DateTimeImmutable  $now  When.
     */
    public static function refusedCharge(string $reference, ?string $issue, Money $asked, \DateTimeImmutable $now): PaymentCharge
    {
        return new PaymentCharge($reference, null, PaymentOutcome::Failed, self::reasonOf($issue), $asked, $now, true, $issue ?? 'UNPROCESSABLE');
    }

    /**
     * The reason a payment PayPal turned down failed for, by the issue it named.
     *
     * @param  ?string  $issue  The issue.
     */
    public static function reasonOf(?string $issue): PaymentFailureReason
    {
        return match (true) {
            in_array($issue, self::PAYER_MUST_ACT, true) => PaymentFailureReason::PayerMustAct,
            in_array($issue, self::NEVER_WORKS, true) => PaymentFailureReason::NeverWorks,
            in_array($issue, self::TRY_AGAIN_LATER, true) => PaymentFailureReason::TryAgainLater,
            default => PaymentFailureReason::ProviderFault,
        };
    }

    /**
     * A refund as the system has it.
     *
     * @param  array<array-key, mixed>  $refund  PayPal's refund.
     * @param  string  $reference  The system's own id for the refund.
     * @param  Money  $asked  What was asked, for a refund that names no amount.
     * @param  \DateTimeImmutable  $now  When, for a refund that names no time.
     *
     * @throws ProviderNonsense When its status or values are not of their shapes.
     */
    public static function refund(array $refund, string $reference, Money $asked, \DateTimeImmutable $now): PaymentRefund
    {
        [$outcome, $reason] = self::refundOutcome($refund['status'] ?? null);

        return new PaymentRefund(
            $reference,
            PayPalValues::id($refund['id'] ?? null),
            $outcome,
            $reason,
            PayPalValues::money($refund['amount'] ?? null) ?? $asked,
            PayPalValues::time($refund['update_time'] ?? null) ?? PayPalValues::time($refund['create_time'] ?? null) ?? $now,
        );
    }

    /**
     * Where a refund of a status stands, and why when it failed.
     *
     * @param  array<array-key, mixed>|scalar|null  $status  PayPal's status for the refund, as decoded.
     * @return array{0: PaymentOutcome, 1: ?PaymentFailureReason}
     *
     * @throws ProviderNonsense When it is not a status PayPal documents.
     */
    public static function refundOutcome(mixed $status): array
    {
        return match ($status) {
            'COMPLETED' => [PaymentOutcome::Succeeded, null],
            'PENDING' => [PaymentOutcome::Pending, null],
            'CANCELLED' => [PaymentOutcome::Failed, PaymentFailureReason::NeverWorks],
            'FAILED' => [PaymentOutcome::Failed, PaymentFailureReason::ProviderFault],
            default => throw new ProviderNonsense('PayPal\'s refund has a status its documentation does not give.'),
        };
    }

    /**
     * A refund PayPal turned down.
     *
     * @param  string  $reference  The system's own id for the refund.
     * @param  ?string  $issue  The issue PayPal named.
     * @param  Money  $asked  What was asked.
     * @param  \DateTimeImmutable  $now  When.
     */
    public static function refusedRefund(string $reference, ?string $issue, Money $asked, \DateTimeImmutable $now): PaymentRefund
    {
        $reason = match (true) {
            in_array($issue, self::REFUND_NEVER_WORKS, true) => PaymentFailureReason::NeverWorks,
            in_array($issue, self::REFUND_LATER, true) => PaymentFailureReason::TryAgainLater,
            default => PaymentFailureReason::ProviderFault,
        };

        return new PaymentRefund($reference, null, PaymentOutcome::Failed, $reason, $asked, $now);
    }

    /**
     * The account an order saved for later, where the payer's account was kept in PayPal's vault.
     *
     * @param  array<array-key, mixed>  $order  The order, or the answer to its capture.
     *
     * @throws ProviderNonsense When the token is not of a token's shape.
     */
    public static function vaultedOf(array $order): ?PaymentSavedMethod
    {
        $source = $order['payment_source'] ?? null;
        $paypal = is_array($source) ? ($source['paypal'] ?? null) : null;
        $attributes = is_array($paypal) ? ($paypal['attributes'] ?? null) : null;
        $vault = is_array($attributes) ? ($attributes['vault'] ?? null) : null;
        if (! is_array($vault) || ($vault['status'] ?? null) !== 'VAULTED' || ! is_string($vault['id'] ?? null)) {
            return null;
        }

        return self::savedAccount($vault['id']);
    }

    /**
     * A payer's account kept in PayPal's vault, as a saved method.
     *
     * @param  string  $token  The vault's id for it.
     *
     * @throws ProviderNonsense When the token is not of a token's shape.
     */
    public static function savedAccount(string $token): PaymentSavedMethod
    {
        return new PaymentSavedMethod($token, PaymentMethodKind::PaymentAccount, self::BRAND);
    }

    /**
     * The payments of an order's only purchase unit.
     *
     * @param  array<array-key, mixed>  $order  The order.
     * @return array<array-key, mixed>
     */
    private static function payments(array $order): array
    {
        $units = $order['purchase_units'] ?? null;
        $unit = is_array($units) && is_array($units[0] ?? null) ? $units[0] : [];
        $payments = $unit['payments'] ?? null;

        return is_array($payments) ? $payments : [];
    }
}
