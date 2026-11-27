<?php

declare(strict_types=1);

namespace Plugins\AffiniPay;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\Capabilities\PluginNonsense;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Memberships\Money;

/**
 * The gateway's records in the system's own terms (its API reference): a transaction, whose `type` is
 * `CHARGE` or `REFUND`, as a charge or a refund, and a saved card as a saved method.
 *
 * A transaction's `status` is `AUTHORIZED`, `COMPLETED`, `PENDING`, `VOIDED` or `FAILED`. A charge made
 * to be taken is taken by the gateway each day once it is authorized, so an authorized charge with
 * `auto_capture` true has succeeded, and one with it false is a hold not yet taken; completed has
 * succeeded; pending waits on the processor and is read again later; failed says why in `failure_code`.
 * A charge that was taken and then voided at the gateway, by an admin in its dashboard, stands as taken,
 * and its void is what was given back of it, in full: a refund of the charge ({@see voidedRefund()}), never
 * a failure, so nothing takes it again. A hold voided was let go. Each code of the reference's list of
 * messages is one reason ({@see reasonOf()}); a code it does not give is a payment company fault, since
 * nothing is then known of the method. Where a transaction stands is read without the system's
 * reference ({@see standing()}), since the gateway also holds what this system did not make: a refund in
 * the dashboard, another application's charge.
 *
 * A saved card's token is its id. Its hints are its `card_type`, the last four digits of its masked
 * `number`, and `exp_month` with `exp_year`; nothing else of it is kept.
 */
final class GatewayRecords
{
    /** The codes the reference gives for a method that will never work: no account, a number refused, a card held or of a type not taken. */
    private const array NEVER_WORKS = ['card_number_invalid', 'card_number_incorrect', 'card_declined_no_account', 'card_declined_hold', 'card_type_not_accepted'];

    /** What is added to a charge's id to name the refund its void is. */
    private const string VOID_MARK = ':voided';

    /** The codes for which the payer must act: an expired card, a security code or an address refused, or the bank to be called. */
    private const array PAYER_MUST_ACT = ['card_expired', 'payment_method_expired', 'card_cvv_incorrect', 'card_avs_rejected', 'card_declined', 'card_declined_refer_to_issuer'];

    /** The codes for which nothing is wrong with the method, and the same charge may work later. */
    private const array TRY_AGAIN_LATER = ['card_declined_insufficient_funds', 'card_declined_limit_exceeded', 'merchant_trans_max_amount_exceeded', 'merchant_trans_daily_count_exceeded', 'merchant_trans_daily_amount_exceeded', 'merchant_trans_monthly_count_exceeded', 'merchant_trans_monthly_amount_exceeded'];

    /** The codes of a decline at the processor that says nothing of the method. */
    private const array COMPANY_FAULT = ['card_declined_processing_error', 'card_processing_error', 'card_processor_not_available', 'settlement_failed'];

    /**
     * Whether a code is one of a decline: an answer that the charge was refused, as against one that the
     * call could not be made.
     *
     * @param  string  $code  A message's code.
     */
    public static function isDecline(string $code): bool
    {
        return in_array($code, [...self::NEVER_WORKS, ...self::PAYER_MUST_ACT, ...self::TRY_AGAIN_LATER, ...self::COMPANY_FAULT], true);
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
            default => PaymentFailureReason::CompanyFault,
        };
    }

    /**
     * Where a transaction of a type stands, in the system's terms, read without the system's reference.
     *
     * @param  array<string, mixed>  $transaction  The transaction, as the gateway answers it.
     * @param  string  $type  `CHARGE` or `REFUND`: what it must be.
     * @param  \DateTimeImmutable  $now  The time now, for a transaction that says no time.
     * @return array{id: string, outcome: PaymentOutcome, reason: ?PaymentFailureReason, amount: Money, at: \DateTimeImmutable, captured: bool, released: bool, detail: string}
     *
     * @throws PluginNonsense When it is not a transaction of that type the reference describes.
     */
    public static function standing(array $transaction, string $type, \DateTimeImmutable $now): array
    {
        if (($transaction['type'] ?? null) !== $type) {
            throw new PluginNonsense('The gateway answered a '.strtolower($type).' with a transaction that is not one.');
        }
        $status = self::status($transaction);
        $held = $type === 'CHARGE' && ($transaction['auto_capture'] ?? true) === false;
        $outcome = match ($status) {
            'AUTHORIZED', 'COMPLETED' => PaymentOutcome::Succeeded,
            'PENDING' => PaymentOutcome::Pending,
            'VOIDED' => $type === 'CHARGE' ? PaymentOutcome::Succeeded : PaymentOutcome::Failed,
            default => PaymentOutcome::Failed,
        };
        $code = self::text($transaction, 'failure_code');

        return [
            'id' => self::id($transaction),
            'outcome' => $outcome,
            'reason' => $outcome === PaymentOutcome::Failed ? ($status === 'VOIDED' ? PaymentFailureReason::CompanyFault : self::reasonOf($code)) : null,
            'amount' => self::money($transaction),
            'at' => self::at($transaction, $now),
            'captured' => ! ($held && ($status === 'AUTHORIZED' || $status === 'VOIDED')),
            'released' => $held && $status === 'VOIDED',
            'detail' => $status === 'VOIDED' ? 'voided' : $code ?? strtolower($status),
        ];
    }

    /**
     * A transaction of type `CHARGE` as a charge, under the system's own reference.
     *
     * @param  array<string, mixed>  $transaction  The transaction, as the gateway answers it.
     * @param  string  $reference  The system's own id for the charge.
     * @param  \DateTimeImmutable  $now  The time now, for a transaction that says no time.
     *
     * @throws PluginNonsense When it is not a charge the reference describes.
     */
    public static function charge(array $transaction, string $reference, \DateTimeImmutable $now): PaymentCharge
    {
        $standing = self::standing($transaction, 'CHARGE', $now);

        return new PaymentCharge($reference, $standing['id'], $standing['outcome'], $standing['reason'], $standing['amount'], $standing['at'], $standing['captured'], $standing['detail'], $standing['released']);
    }

    /**
     * A transaction of type `REFUND` as a refund, under the system's own reference.
     *
     * @param  array<string, mixed>  $transaction  The transaction, as the gateway answers it.
     * @param  string  $reference  The system's own id for the refund.
     * @param  \DateTimeImmutable  $now  The time now, for a transaction that says no time.
     *
     * @throws PluginNonsense When it is not a refund the reference describes.
     */
    public static function refund(array $transaction, string $reference, \DateTimeImmutable $now): PaymentRefund
    {
        $standing = self::standing($transaction, 'REFUND', $now);

        return new PaymentRefund($reference, $standing['id'], $standing['outcome'], $standing['reason'], $standing['amount'], $standing['at']);
    }

    /**
     * What a charge taken and then voided gave back: the refund its void is, in full of what was left of
     * it, named by the charge's id with a mark no id of the gateway's holds, at the moment it was voided;
     * null for any other transaction, a hold let go among them.
     *
     * @param  array<string, mixed>  $transaction  The transaction, as the gateway answers it.
     * @param  \DateTimeImmutable  $now  The time now, for a transaction that says no time.
     * @return ?array{id: string, chargeId: string, amount: Money, at: \DateTimeImmutable}
     *
     * @throws PluginNonsense When it is not a transaction the reference describes.
     */
    public static function voidedRefund(array $transaction, \DateTimeImmutable $now): ?array
    {
        if (($transaction['type'] ?? null) !== 'CHARGE' || ($transaction['status'] ?? null) !== 'VOIDED') {
            return null;
        }
        $standing = self::standing($transaction, 'CHARGE', $now);
        if ($standing['released']) {
            return null;
        }
        $refunded = self::whole($transaction['amount_refunded'] ?? null) ?? 0;
        $left = $standing['amount']->minus(new Money($refunded, $standing['amount']->currency));
        $left = $left->amount < 0 ? new Money(0, $left->currency) : $left;
        $at = self::moment(self::text($transaction, 'modified')) ?? $now;

        return ['id' => $standing['id'].self::VOID_MARK, 'chargeId' => $standing['id'], 'amount' => $left, 'at' => $at];
    }

    /**
     * A saved card as a saved method.
     *
     * @param  array<string, mixed>  $card  The card, as the gateway answers it, its number masked.
     *
     * @throws PluginNonsense When it carries no id, or a hint not of its shape.
     */
    public static function savedMethod(array $card): PaymentSavedMethod
    {
        $id = self::text($card, 'id');
        if ($id === null) {
            throw new PluginNonsense('A saved card the gateway answered carries no id.');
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
            PaymentMethodType::Card,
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
     * @throws PluginNonsense When it has none.
     */
    public static function id(array $record): string
    {
        $id = self::text($record, 'id');
        if ($id === null) {
            throw new PluginNonsense('A record the gateway answered carries no id.');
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
     * @throws PluginNonsense When it gives another.
     */
    private static function status(array $transaction): string
    {
        $status = $transaction['status'] ?? null;
        if (! in_array($status, ['AUTHORIZED', 'COMPLETED', 'PENDING', 'VOIDED', 'FAILED'], true)) {
            throw new PluginNonsense('The gateway answered a transaction with a status its reference does not give.');
        }

        return $status;
    }

    /**
     * A transaction's amount, in minor units of its currency.
     *
     * @param  array<string, mixed>  $transaction  The transaction.
     *
     * @throws PluginNonsense When it has no whole amount or names no currency, which is never assumed.
     */
    private static function money(array $transaction): Money
    {
        $amount = $transaction['amount'] ?? null;
        $currency = $transaction['currency'] ?? null;
        if (! is_int($amount) || $amount < 0 || ! is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new PluginNonsense('The gateway answered a transaction with no whole amount in a currency.');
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
