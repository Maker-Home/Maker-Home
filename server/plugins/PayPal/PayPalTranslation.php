<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Memberships\Money;

/**
 * PayPal's words for a payment, a refund and a saved account, as its Orders v2, Payments v2 and Vault v3
 * references give them, turned into the system's own terms (docs/design.md section 8.2, PAY-21).
 *
 * A capture that is `COMPLETED` has succeeded, and so has one later refunded in whole or in part, since
 * the money was taken; `PENDING` is pending; `FAILED` is PayPal failing on its side. A capture that is
 * `DECLINED` was turned down by the card's bank, and the reason is read from the processor response PayPal
 * gives with it ({@see declineReason()}). A call PayPal turned down names an issue, and each issue that
 * refuses a payment maps to one reason: the payer must act where PayPal asks for the payer to be sent
 * back to it, the method never works where PayPal refused the payment for good, and try again later where
 * only a limit stood in the way; any other issue is PayPal's fault. A refund is read the same way.
 *
 * The bank's codes are mapped from PayPal's own reference of an order's processor response, its
 * `response_code` and `payment_advice_code` (the Orders v2 reference, and the processor response code and
 * payment advice code models of PayPal's server library), to the reasons PAY-21 acts on: try again later
 * and PayPal's fault are retried, and the payer must act and never works ask the member for another method
 * at once. A code that only says the bank may say yes later (funds short, a limit reached, the bank out of
 * reach for now, "retry") is try again later; one of PayPal's or the network's own systems failing is
 * PayPal's fault; one the cardholder can put right (an expired card, a card the bank replaced, a security
 * code, address or bank check that failed, a call to the bank) is the payer must act; and every other
 * code, one PayPal does not document and a decline that names none among them, never works, the side
 * that does not charge the same card again unasked. An advice code that says to stop charging the card,
 * or to get its new details, asks for another method whatever the response code says.
 *
 * A method PayPal's vault keeps is a payer's PayPal account, shown under PayPal's name, or a card, shown
 * by its brand in the usual spelling of its network's name, its last four digits and its expiry where PayPal gives them; its token is the vault's id.
 */
final class PayPalTranslation
{
    /** The issues on which the payer must act, at PayPal. */
    private const array PAYER_MUST_ACT = ['INSTRUMENT_DECLINED', 'PAYER_ACTION_REQUIRED', 'ORDER_NOT_APPROVED', 'PAYER_CANNOT_PAY', 'ORDER_EXPIRED', 'REDIRECT_PAYER_FOR_ALTERNATE_FUNDING', 'CARD_EXPIRED', 'PAYMENT_SOURCE_DECLINED_BY_PROCESSOR'];

    /**
     * The issues on which the payment will never be taken: among them a saved method's vault id PayPal
     * does not have, or that is not of the type of method it was sent as, which its Orders v2 errors give.
     */
    public const array NEVER_WORKS = ['TRANSACTION_REFUSED', 'COMPLIANCE_VIOLATION', 'PAYER_ACCOUNT_LOCKED_OR_CLOSED', 'PAYER_ACCOUNT_RESTRICTED', 'INVALID_VAULT_ID', 'MISMATCHED_VAULT_ID_TO_PAYMENT_SOURCE'];

    /** The issues on which the same payment may be taken later. */
    private const array TRY_AGAIN_LATER = ['MAX_NUMBER_OF_PAYMENT_ATTEMPTS_EXCEEDED', 'TRANSACTION_LIMIT_EXCEEDED'];

    /** The issues on which a refund will never be made. */
    private const array REFUND_NEVER_WORKS = ['CAPTURE_FULLY_REFUNDED', 'REFUND_AMOUNT_EXCEEDED', 'REFUND_TIME_LIMIT_EXCEEDED', 'REFUND_NOT_ALLOWED', 'REFUND_CAPTURE_CURRENCY_MISMATCH', 'TRANSACTION_DISPUTED'];

    /** The issues on which a refund may be made later. */
    private const array REFUND_LATER = ['REFUND_FAILED_INSUFFICIENT_FUNDS', 'PENDING_CAPTURE'];

    /**
     * The bank's response codes on which the same charge may be taken later, as PayPal's reference names
     * them: INSUFFICIENT_FUNDS, TX_ATTEMPTS_EXCEED_LIMIT, ISSUER_NOT_AVAILABLE_RETRIABLE,
     * DECLINED_PLEASE_RETRY, AMOUNT_EXCEEDED, EXCEEDS_FREQUENCY_LIMIT, EXCEEDS_NETWORK_FREQUENCY_LIMIT and
     * DECLINE_THRESHOLD_BREACH.
     */
    public const array DECLINE_TRY_AGAIN_LATER = ['5120', '5710', '5920', '9100', 'PPAX', 'PPEL', 'PPNL', 'PPDT'];

    /**
     * The codes of PayPal's or the network's own systems failing: SYSTEM_MALFUNCTION, PROCESSOR_SYSTEM_ERROR,
     * FATAL_COMMUNICATION_ERROR, RETRIABLE_COMMUNICATION_ERROR, SYSTEM_UNAVAILABLE, INTERNAL_SYSTEM_ERROR and
     * NETWORK_ERROR.
     */
    public const array DECLINE_COMPANY_FAULT = ['0960', '8000', '8100', '8110', '8220', 'PPER', 'PPNT'];

    /**
     * The codes the cardholder can put right: REFERRAL, CVV2_FAILURE_POSSIBLE_RETRY_WITH_CVV,
     * INVALID_EXPIRATION, INVALID_CARD_VERIFICATION_VALUE, CVV2_FAILURE, AVS_FAILURE, EXPIRED_CARD,
     * DECLINED_SCA_REQUIRED, CARD_NOT_ACTIVATED, DECLINED_DUE_TO_UPDATED_ACCOUNT, ERROR_3DS,
     * AUTHENTICATION_FAILED, HOLD_CALL_CENTER, CONTINGENCIES_NOT_RESOLVED, CVV_FAILURE, BILLING_ADDRESS,
     * SECURE_ERROR_3DS, EXPIRED_FUNDING_INSTRUMENT and EXPIRY_DATE.
     */
    public const array DECLINE_PAYER_MUST_ACT = ['0100', '00N7', '1380', '1382', '5110', '5170', '5400', '5650', '5930', '5950', '7700', '7710', '9530', 'PCNR', 'PCVV', 'PPAD', 'PPD3', 'PPEF', 'PPEX'];

    /**
     * The advice codes on which the card is not to be charged again: the account closed as fraudulent, and
     * every recurring payment stopped by the cardholder.
     */
    private const array ADVICE_NEVER_WORKS = ['03', '21'];

    /** The advice code on which the card's new details are to be got first. */
    private const string ADVICE_NEW_DETAILS = '01';

    /**
     * A card's brand as PayPal names it, by the brands its reference lists for a card in its order, in the usual
     * spelling of each network's name. A brand not here is passed on as PayPal gave it.
     */
    public const array CARD_BRANDS = [
        'VISA' => 'Visa',
        'MASTERCARD' => 'Mastercard',
        'DISCOVER' => 'Discover',
        'AMEX' => 'American Express',
        'SOLO' => 'Solo',
        'JCB' => 'JCB',
        'STAR' => 'Star',
        'DELTA' => 'Delta',
        'SWITCH' => 'Switch',
        'MAESTRO' => 'Maestro',
        'CB_NATIONALE' => 'Carte Bancaire',
        'CONFIGOGA' => 'Configoga',
        'CONFIDIS' => 'Confidis',
        'ELECTRON' => 'Visa Electron',
        'CETELEM' => 'Cetelem',
        'CHINA_UNION_PAY' => 'UnionPay',
        'DINERS' => 'Diners Club',
        'ELO' => 'Elo',
        'HIPER' => 'Hiper',
        'HIPERCARD' => 'Hipercard',
        'RUPAY' => 'RuPay',
        'GE' => 'GE Capital',
        'SYNCHRONY' => 'Synchrony',
        'EFTPOS' => 'eftpos',
        'CARTE_BANCAIRE' => 'Carte Bancaire',
        'STAR_ACCESS' => 'Star Access',
        'PULSE' => 'Pulse',
        'NYCE' => 'NYCE',
        'ACCEL' => 'Accel',
    ];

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
     * Whether an order's only purchase unit holds a capture of an id.
     *
     * @param  array<array-key, mixed>  $order  The order.
     * @param  string  $captureId  PayPal's id for the capture.
     */
    public static function holdsCapture(array $order, string $captureId): bool
    {
        $captures = self::payments($order)['captures'] ?? null;
        foreach (is_array($captures) ? $captures : [] as $capture) {
            if (is_array($capture) && ($capture['id'] ?? null) === $captureId) {
                return true;
            }
        }

        return false;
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
            if (is_array($refund) && PayPalValues::keeps($refund['custom_id'] ?? null, $reference)) {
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
     * @throws PluginNonsense When the capture names another reference, names an amount that does not read,
     *                        or its values are not of their shapes.
     */
    public static function charge(array $capture, string $reference, Money $asked, \DateTimeImmutable $now): PaymentCharge
    {
        $kept = $capture['custom_id'] ?? null;
        if ($kept !== null && ! PayPalValues::keeps($kept, $reference)) {
            throw new PluginNonsense('PayPal\'s capture keeps another reference than the charge asked about.');
        }
        $status = is_string($capture['status'] ?? null) ? $capture['status'] : '';
        [$outcome, $reason] = self::captureOutcome($capture);
        $details = $capture['status_details'] ?? null;
        $why = is_array($details) && is_string($details['reason'] ?? null) && preg_match('/^[A-Z_]{1,60}$/', $details['reason']) === 1 ? ' '.$details['reason'] : '';
        $code = self::processorCode($capture, 'response_code', '/^[A-Z0-9]{4}\z/');
        $why .= $status === 'DECLINED' && $code !== null ? ' '.$code : '';

        return new PaymentCharge(
            $reference,
            PayPalValues::id($capture['id'] ?? null),
            $outcome,
            $reason,
            self::amountOf($capture, $asked),
            PayPalValues::time($capture['update_time'] ?? null) ?? PayPalValues::time($capture['create_time'] ?? null) ?? $now,
            true,
            $status.$why,
        );
    }

    /**
     * Where a capture stands by its status, and why when it failed.
     *
     * @param  array<array-key, mixed>  $capture  The capture.
     * @return array{0: PaymentOutcome, 1: ?PaymentFailureReason}
     *
     * @throws PluginNonsense When its status is not one PayPal documents.
     */
    public static function captureOutcome(array $capture): array
    {
        return match ($capture['status'] ?? null) {
            'COMPLETED', 'PARTIALLY_REFUNDED', 'REFUNDED' => [PaymentOutcome::Succeeded, null],
            'PENDING' => [PaymentOutcome::Pending, null],
            'DECLINED' => [PaymentOutcome::Failed, self::declineReason($capture)],
            'FAILED' => [PaymentOutcome::Failed, PaymentFailureReason::CompanyFault],
            default => throw new PluginNonsense('PayPal\'s capture has a status its documentation does not give.'),
        };
    }

    /**
     * The capture a refund gives back from, by the refund's `up` link to it; null where it names none.
     *
     * @param  array<array-key, mixed>  $refund  The refund.
     */
    public static function captureOfRefund(array $refund): ?string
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

    /**
     * Why a capture the card's bank turned down failed, by the processor response PayPal gives with it: its
     * advice code where that says to stop or to get the card's new details, else its response code, and
     * never works for a code PayPal does not document or a decline that names none.
     *
     * @param  array<array-key, mixed>  $capture  The capture.
     */
    public static function declineReason(array $capture): PaymentFailureReason
    {
        $advice = self::processorCode($capture, 'payment_advice_code', '/^[0-9]{2}\z/');
        if (in_array($advice, self::ADVICE_NEVER_WORKS, true)) {
            return PaymentFailureReason::NeverWorks;
        }
        if ($advice === self::ADVICE_NEW_DETAILS) {
            return PaymentFailureReason::PayerMustAct;
        }
        $code = self::processorCode($capture, 'response_code', '/^[A-Z0-9]{4}\z/');

        return match (true) {
            in_array($code, self::DECLINE_TRY_AGAIN_LATER, true) => PaymentFailureReason::TryAgainLater,
            in_array($code, self::DECLINE_COMPANY_FAULT, true) => PaymentFailureReason::CompanyFault,
            in_array($code, self::DECLINE_PAYER_MUST_ACT, true) => PaymentFailureReason::PayerMustAct,
            default => PaymentFailureReason::NeverWorks,
        };
    }

    /**
     * One code of a capture's processor response, where it is of its documented form; null otherwise.
     *
     * @param  array<array-key, mixed>  $capture  The capture.
     * @param  string  $name  The code's field.
     * @param  string  $form  What the code looks like.
     */
    private static function processorCode(array $capture, string $name, string $form): ?string
    {
        $response = $capture['processor_response'] ?? null;
        $code = is_array($response) ? ($response[$name] ?? null) : null;

        return is_string($code) && preg_match($form, $code) === 1 ? $code : null;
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
            default => PaymentFailureReason::CompanyFault,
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
     * @throws PluginNonsense When its status or values are not of their shapes, or it names an amount
     *                        that does not read.
     */
    public static function refund(array $refund, string $reference, Money $asked, \DateTimeImmutable $now): PaymentRefund
    {
        [$outcome, $reason] = self::refundOutcome($refund['status'] ?? null);

        return new PaymentRefund(
            $reference,
            PayPalValues::id($refund['id'] ?? null),
            $outcome,
            $reason,
            self::amountOf($refund, $asked),
            PayPalValues::time($refund['update_time'] ?? null) ?? PayPalValues::time($refund['create_time'] ?? null) ?? $now,
        );
    }

    /**
     * Where a refund of a status stands, and why when it failed.
     *
     * @param  array<array-key, mixed>|scalar|null  $status  PayPal's status for the refund, as decoded.
     * @return array{0: PaymentOutcome, 1: ?PaymentFailureReason}
     *
     * @throws PluginNonsense When it is not a status PayPal documents.
     */
    public static function refundOutcome(mixed $status): array
    {
        return match ($status) {
            'COMPLETED' => [PaymentOutcome::Succeeded, null],
            'PENDING' => [PaymentOutcome::Pending, null],
            'CANCELLED' => [PaymentOutcome::Failed, PaymentFailureReason::NeverWorks],
            'FAILED' => [PaymentOutcome::Failed, PaymentFailureReason::CompanyFault],
            default => throw new PluginNonsense('PayPal\'s refund has a status its documentation does not give.'),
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
            default => PaymentFailureReason::CompanyFault,
        };

        return new PaymentRefund($reference, null, PaymentOutcome::Failed, $reason, $asked, $now);
    }

    /**
     * The method an order saved for later, where the payer's account or card was kept in PayPal's vault:
     * none while the vault's status is not `VAULTED`, since PayPal names no id before.
     *
     * @param  array<array-key, mixed>  $order  The order, or the answer to its capture.
     *
     * @throws PluginNonsense When the token or a hint is not of its shape.
     */
    public static function vaultedOf(array $order): ?SavedPaymentMethod
    {
        $source = $order['payment_source'] ?? null;
        foreach (['card', 'paypal'] as $type) {
            $method = is_array($source) ? ($source[$type] ?? null) : null;
            $attributes = is_array($method) ? ($method['attributes'] ?? null) : null;
            $vault = is_array($attributes) ? ($attributes['vault'] ?? null) : null;
            if (is_array($method) && is_array($vault) && ($vault['status'] ?? null) === 'VAULTED' && is_string($vault['id'] ?? null)) {
                return $type === 'card' ? self::savedCard($vault['id'], $method) : self::savedAccount($vault['id']);
            }
        }

        return null;
    }

    /**
     * The method a payment token of the vault holds, as PayPal's answer to making or reading one gives it:
     * a card where its payment source is a card, else a PayPal account.
     *
     * @param  string  $token  The vault's id for it.
     * @param  array<array-key, mixed>  $paymentToken  The payment token.
     *
     * @throws PluginNonsense When the token or a hint is not of its shape.
     */
    public static function savedMethod(string $token, array $paymentToken): SavedPaymentMethod
    {
        $source = $paymentToken['payment_source'] ?? null;
        $card = is_array($source) ? ($source['card'] ?? null) : null;

        return is_array($card) ? self::savedCard($token, $card) : self::savedAccount($token);
    }

    /**
     * The type of method a payment token of the vault holds, as PayPal's answer to reading it names it:
     * `card` or `paypal`; null for any other, which this plugin never saves.
     *
     * @param  array<array-key, mixed>  $paymentToken  The payment token.
     */
    public static function methodType(array $paymentToken): ?string
    {
        $source = $paymentToken['payment_source'] ?? null;
        foreach (['card', 'paypal'] as $type) {
            if (is_array($source) && is_array($source[$type] ?? null)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * A card kept in PayPal's vault, as a saved method: its brand, its last four digits, and its expiry,
     * which PayPal writes as year and month. Nothing else of the card is read.
     *
     * @param  string  $token  The vault's id for it.
     * @param  array<array-key, mixed>  $card  The card, as PayPal shows it.
     *
     * @throws PluginNonsense When the token is not of a token's shape.
     */
    public static function savedCard(string $token, array $card): SavedPaymentMethod
    {
        $brand = is_string($card['brand'] ?? null) && preg_match('/^[A-Z_]{2,30}$/', $card['brand']) === 1 ? self::cardBrand($card['brand']) : null;
        $lastFour = is_string($card['last_digits'] ?? null) && preg_match('/^\d{4}\z/', $card['last_digits']) === 1 ? $card['last_digits'] : null;
        $expiry = is_string($card['expiry'] ?? null) && preg_match('/^(\d{4})-(0[1-9]|1[0-2])\z/', $card['expiry'], $parts) === 1 ? [(int) $parts[2], (int) $parts[1]] : [null, null];

        return new SavedPaymentMethod($token, PaymentMethodType::Card, $brand, $lastFour, $expiry[0], $expiry[1]);
    }

    /**
     * A card's brand in the usual spelling of its network's name, as {@see CARD_BRANDS} gives it; one
     * not there as PayPal gave it.
     *
     * @param  string  $brand  The brand, as PayPal names it.
     */
    public static function cardBrand(string $brand): string
    {
        return self::CARD_BRANDS[$brand] ?? $brand;
    }

    /**
     * A payer's account kept in PayPal's vault, as a saved method.
     *
     * @param  string  $token  The vault's id for it.
     *
     * @throws PluginNonsense When the token is not of a token's shape.
     */
    public static function savedAccount(string $token): SavedPaymentMethod
    {
        return new SavedPaymentMethod($token, PaymentMethodType::PaymentAccount, self::BRAND);
    }

    /**
     * The amount a capture or a refund names: what was asked only where it names none, since the guard
     * holds the charge to what was asked and an echo of it would pass whatever PayPal took (R319).
     *
     * @param  array<array-key, mixed>  $payment  The capture or the refund.
     * @param  Money  $asked  What was asked.
     *
     * @throws PluginNonsense When it names an amount that is not of PayPal's form.
     */
    private static function amountOf(array $payment, Money $asked): Money
    {
        if (! array_key_exists('amount', $payment) || $payment['amount'] === null) {
            return $asked;
        }

        return PayPalValues::money($payment['amount']) ?? throw new PluginNonsense('PayPal names an amount that is not of its documented form.');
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
