<?php

declare(strict_types=1);

namespace Providers\AffiniPay;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\Capabilities\ProviderNonsense;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodKind;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Memberships\Money;

/**
 * The gateway's records in the system's own terms (its API reference): a transaction, whose `type` is
 * `CHARGE` or `REFUND`, as a charge or a refund, and a saved card as a saved method.
 *
 * A transaction's `status` is `AUTHORIZED`, `COMPLETED`, `PENDING`, `VOIDED` or `FAILED`. A charge made
 * to be taken is taken by the gateway each day once it is authorized, so an authorized charge with
 * `auto_capture` true has succeeded, and one with it false is a hold not yet taken; completed has
 * succeeded; pending waits on the processor and is read again later; a void took nothing, and reads as
 * failed at the provider's side; failed says why in `failure_code`. Each code of the reference's list of
 * messages is one reason ({@see reasonOf()}); a code it does not give is a fault of the provider's, since
 * nothing is then known of the method.
 *
 * A saved card's token is its id. Its hints are its `card_type`, the last four digits of its masked
 * `number`, and `exp_month` with `exp_year`; nothing else of it is kept.
 */
final class GatewayRecords
{
    /** The codes the reference gives for a method that will never work: no account, a number refused, a card held or of a kind not taken. */
    private const array NEVER_WORKS = ['card_number_invalid', 'card_number_incorrect', 'card_declined_no_account', 'card_declined_hold', 'card_type_not_accepted', 'no_account_for_payment_method', 'incorrect_payment_type'];

    /** The codes for which the payer must act: an expired card, a security code or an address refused, or the bank to be called. */
    private const array PAYER_MUST_ACT = ['card_expired', 'payment_method_expired', 'card_cvv_incorrect', 'card_avs_rejected', 'card_declined', 'card_declined_refer_to_issuer'];

    /** The codes for which nothing is wrong with the method, and the same charge may work later. */
    private const array TRY_AGAIN_LATER = ['card_declined_insufficient_funds', 'card_declined_limit_exceeded', 'merchant_trans_max_amount_exceeded', 'merchant_trans_daily_count_exceeded', 'merchant_trans_daily_amount_exceeded', 'merchant_trans_monthly_count_exceeded', 'merchant_trans_monthly_amount_exceeded'];

    /** The codes of a decline at the processor that says nothing of the method. */
    private const array PROVIDER_FAULT = ['card_declined_processing_error', 'card_processing_error', 'card_processor_not_available', 'settlement_failed'];

    /**
     * Whether a code is one of a decline: an answer that the charge was refused, as against one that the
     * call could not be made.
     *
     * @param  string  $code  A message's code.
     */
    public static function isDecline(string $code): bool
    {
        return in_array($code, [...self::NEVER_WORKS, ...self::PAYER_MUST_ACT, ...self::TRY_AGAIN_LATER, ...self::PROVIDER_FAULT], true);
    }

    /**
     * The reason a code gives a failed charge or refund.
     *
     * @param  ?string  $code  The `failure_code`, or a message's code.
     */
    public static function reasonOf(?string $code): PaymentFailureReason
    {
        return match (true) {
            in_array($code, self::NEVER_WORKS, true) => PaymentFailureReason::NeverWorks,
            in_array($code, self::PAYER_MUST_ACT, true) => PaymentFailureReason::PayerMustAct,
            in_array($code, self::TRY_AGAIN_LATER, true) => PaymentFailureReason::TryAgainLater,
            default => PaymentFailureReason::ProviderFault,
        };
    }

    /**
     * A transaction of type `CHARGE` as a charge, under the system's own reference.
     *
     * @param  array<string, mixed>  $transaction  The transaction, as the gateway answers it.
     * @param  string  $reference  The system's own id for the charge.
     * @param  \DateTimeImmutable  $now  The time now, for a transaction that says no time.
     *
     * @throws ProviderNonsense When it is not a charge the reference describes.
     */
    public static function charge(array $transaction, string $reference, \DateTimeImmutable $now): PaymentCharge
    {
        if (($transaction['type'] ?? null) !== 'CHARGE') {
            throw new ProviderNonsense('The gateway answered a charge with a transaction that is not one.');
        }
        $status = self::status($transaction);
        $failed = $status === 'FAILED' || $status === 'VOIDED';
        $hold = $status === 'AUTHORIZED' && ($transaction['auto_capture'] ?? true) === false;
        $outcome = match ($status) {
            'AUTHORIZED', 'COMPLETED' => PaymentOutcome::Succeeded,
            'PENDING' => PaymentOutcome::Pending,
            default => PaymentOutcome::Failed,
        };
        $code = self::text($transaction, 'failure_code');

        return new PaymentCharge(
            $reference,
            self::id($transaction),
            $outcome,
            $failed ? ($status === 'VOIDED' ? PaymentFailureReason::ProviderFault : self::reasonOf($code)) : null,
            self::money($transaction),
            self::at($transaction, $now),
            ! $hold,
            $status === 'VOIDED' ? 'voided' : $code ?? strtolower($status),
        );
    }

    /**
     * A transaction of type `REFUND` as a refund, under the system's own reference.
     *
     * @param  array<string, mixed>  $transaction  The transaction, as the gateway answers it.
     * @param  string  $reference  The system's own id for the refund.
     * @param  \DateTimeImmutable  $now  The time now, for a transaction that says no time.
     *
     * @throws ProviderNonsense When it is not a refund the reference describes.
     */
    public static function refund(array $transaction, string $reference, \DateTimeImmutable $now): PaymentRefund
    {
        if (($transaction['type'] ?? null) !== 'REFUND') {
            throw new ProviderNonsense('The gateway answered a refund with a transaction that is not one.');
        }
        $status = self::status($transaction);
        $outcome = match ($status) {
            'AUTHORIZED', 'COMPLETED' => PaymentOutcome::Succeeded,
            'PENDING' => PaymentOutcome::Pending,
            default => PaymentOutcome::Failed,
        };

        return new PaymentRefund(
            $reference,
            self::id($transaction),
            $outcome,
            $outcome === PaymentOutcome::Failed ? self::reasonOf(self::text($transaction, 'failure_code')) : null,
            self::money($transaction),
            self::at($transaction, $now),
        );
    }

    /**
     * A saved card as a saved method.
     *
     * @param  array<string, mixed>  $card  The card, as the gateway answers it, its number masked.
     *
     * @throws ProviderNonsense When it carries no id, or a hint not of its shape.
     */
    public static function savedMethod(array $card): PaymentSavedMethod
    {
        $id = self::text($card, 'id');
        if ($id === null) {
            throw new ProviderNonsense('A saved card the gateway answered carries no id.');
        }
        $number = self::text($card, 'number');
        $lastFour = $number !== null && preg_match('/(\d{4})$/', $number, $match) === 1 ? $match[1] : null;
        $month = self::whole($card['exp_month'] ?? null);
        $year = self::whole($card['exp_year'] ?? null);
        if ($year !== null && $year < 100) {
            $year += 2000;
        }
        $brand = self::text($card, 'card_type');
        $brand = $brand !== null && mb_strlen($brand) <= PaymentSavedMethod::BRAND_MAX_LENGTH ? $brand : null;

        return new PaymentSavedMethod(
            $id,
            PaymentMethodKind::Card,
            $brand,
            $lastFour,
            $month !== null && $year !== null ? $month : null,
            $month !== null && $year !== null ? $year : null,
        );
    }

    /**
     * The gateway's id for a record.
     *
     * @param  array<string, mixed>  $record  The record.
     *
     * @throws ProviderNonsense When it has none.
     */
    public static function id(array $record): string
    {
        $id = self::text($record, 'id');
        if ($id === null) {
            throw new ProviderNonsense('A record the gateway answered carries no id.');
        }

        return $id;
    }

    /**
     * A text field of a record; null when it is missing, empty or not text.
     *
     * @param  array<array-key, mixed>  $record  The record.
     * @param  string  $field  The field.
     */
    public static function text(array $record, string $field): ?string
    {
        $value = $record[$field] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * A transaction's status, one the reference gives.
     *
     * @param  array<string, mixed>  $transaction  The transaction.
     *
     * @throws ProviderNonsense When it gives another.
     */
    private static function status(array $transaction): string
    {
        $status = $transaction['status'] ?? null;
        if (! in_array($status, ['AUTHORIZED', 'COMPLETED', 'PENDING', 'VOIDED', 'FAILED'], true)) {
            throw new ProviderNonsense('The gateway answered a transaction with a status its reference does not give.');
        }

        return $status;
    }

    /**
     * A transaction's amount, in minor units of its currency.
     *
     * @param  array<string, mixed>  $transaction  The transaction.
     *
     * @throws ProviderNonsense When it has no whole amount or no currency.
     */
    private static function money(array $transaction): Money
    {
        $amount = $transaction['amount'] ?? null;
        $currency = $transaction['currency'] ?? 'USD';
        if (! is_int($amount) || $amount < 0 || ! is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new ProviderNonsense('The gateway answered a transaction with no whole amount in a currency.');
        }

        return new Money($amount, $currency);
    }

    /**
     * When a transaction came to stand where it does: when it completed, else when it last changed, else
     * when it was made, else now.
     *
     * @param  array<string, mixed>  $transaction  The transaction.
     * @param  \DateTimeImmutable  $now  The time now.
     */
    private static function at(array $transaction, \DateTimeImmutable $now): \DateTimeImmutable
    {
        foreach (['completion_timestamp', 'modified', 'created'] as $field) {
            $moment = self::moment(self::text($transaction, $field));
            if ($moment !== null) {
                return $moment;
            }
        }

        return $now;
    }

    /**
     * A moment the gateway writes, in ISO 8601; null when it is not one.
     *
     * @param  ?string  $text  The text.
     */
    public static function moment(?string $text): ?\DateTimeImmutable
    {
        if ($text === null || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/', $text) !== 1) {
            return null;
        }
        try {
            return (new \DateTimeImmutable($text))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * A whole number the gateway writes as a number or as digits; null otherwise.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  A value of a record, as JSON gives it.
     */
    private static function whole(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) && strlen($value) <= 4 ? (int) $value : null;
    }
}
