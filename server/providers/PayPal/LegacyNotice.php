<?php

declare(strict_types=1);

namespace Providers\PayPal;

use App\Contracts\Capabilities\ProviderNonsense;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Enums\Integrations\SubscriptionReportKind;
use App\Support\Integrations\PaymentFields;

/**
 * One of PayPal's legacy notifications about a subscription it runs itself (docs/design.md section 8.8,
 * PAY-54, PAY-56), read from its form-encoded body as PayPal's variables reference gives it. It carries
 * no signature, so nothing here is believed until PayPal has confirmed the message ({@see
 * LegacyConfirmation}); before that only the record it says it is about is read, to order and hold it.
 *
 * The record is the subscription, `subscr_id` or, for a recurring payments profile, `recurring_payment_id`,
 * so a subscription's messages are worked in order; a message that names neither is about its payment
 * (`parent_txn_id`, else `txn_id`). Values are decoded from the character set `charset` names.
 *
 * What it reports, in the system's terms:
 * a payment (`subscr_payment`, `recurring_payment`, or a message with no type) that is `Completed` is a
 * payment received; one `Denied`, `Failed`, `Voided` or `Expired`, and `subscr_failed`,
 * `recurring_payment_failed` and `recurring_payment_skipped`, a payment failed; one `Refunded` or
 * `Reversed`, a refund of the payment `parent_txn_id` names; `subscr_cancel`, `subscr_eot`,
 * `recurring_payment_profile_cancel`, `recurring_payment_expired` and
 * `recurring_payment_suspended_due_to_max_failed_payment` the subscription ended; anything else, other.
 * A payment is named by its id with its status, since an id alone may come more than once. The time is
 * PayPal's own, `payment_date` or `subscr_date` in PayPal's time zone, so a subscription's reports are
 * ordered by when PayPal says each happened (INT-16). A message about no subscription reports nothing.
 */
final readonly class LegacyNotice
{
    /** The types that report the subscription ended. */
    private const array ENDED = ['subscr_cancel', 'subscr_eot', 'recurring_payment_profile_cancel', 'recurring_payment_expired', 'recurring_payment_suspended_due_to_max_failed_payment'];

    /** The types that report a payment failed, whatever its status. */
    private const array FAILED = ['subscr_failed', 'recurring_payment_failed', 'recurring_payment_skipped'];

    /** The types of a payment, whose status says what became of it. */
    private const array PAYMENTS = ['subscr_payment', 'recurring_payment', 'web_accept', 'express_checkout', ''];

    /** The statuses of a payment that failed. */
    private const array FAILED_STATUSES = ['Denied', 'Failed', 'Voided', 'Expired'];

    /** The statuses of a payment given back. */
    private const array REFUNDED_STATUSES = ['Refunded', 'Reversed'];

    /** How PayPal writes a time. */
    private const string TIME_FORMAT = 'H:i:s M j, Y T';

    /**
     * @param  array<string, string>  $fields  The message's variables, decoded, by name.
     * @param  string  $recordKey  The record it is about.
     */
    private function __construct(
        private array $fields,
        public string $recordKey,
    ) {}

    /**
     * Read a message's body.
     *
     * @param  string  $body  The body, as it arrived.
     * @return self|string The message; why it is not one of PayPal's, in words that carry nothing of it.
     */
    public static function read(#[\SensitiveParameter] string $body): self|string
    {
        if ($body === '' || strlen($body) > 20_000) {
            return 'The call is not a legacy notification of PayPal\'s.';
        }
        parse_str($body, $parsed);
        $charset = is_string($parsed['charset'] ?? null) ? $parsed['charset'] : 'UTF-8';
        $fields = [];
        foreach ($parsed as $name => $value) {
            if (is_string($name) && is_string($value) && preg_match('/^[a-z0-9_]{1,64}$/', $name) === 1) {
                $decoded = self::utf8($value, $charset);
                if ($decoded !== null) {
                    $fields[$name] = $decoded;
                }
            }
        }
        if (! isset($fields['txn_type']) && ! isset($fields['payment_status'])) {
            return 'The call is not a legacy notification of PayPal\'s.';
        }
        $key = self::idOf($fields, 'subscr_id') ?? self::idOf($fields, 'recurring_payment_id');
        $payment = self::idOf($fields, 'parent_txn_id') ?? self::idOf($fields, 'txn_id');
        if ($key === null && $payment !== null) {
            $key = 'payment:'.$payment;
        }

        return new self($fields, $key ?? 'legacyNotification');
    }

    /**
     * Whether the message was meant for the account in the settings: its `receiver_id` is the account's
     * merchant id, or, for a message that carries none, its `receiver_email` or `business` is the
     * account's primary address.
     *
     * @param  PayPalSettings  $settings  The account.
     */
    public function meantFor(PayPalSettings $settings): bool
    {
        $receiver = $this->fields['receiver_id'] ?? null;
        if ($receiver !== null) {
            return $settings->merchantId !== null && hash_equals($settings->merchantId, $receiver);
        }
        $address = strtolower($this->fields['receiver_email'] ?? $this->fields['business'] ?? '');

        return $settings->accountEmail !== null && $address !== '' && hash_equals($settings->accountEmail, $address);
    }

    /**
     * What the message reports, once PayPal has confirmed it; null for a message about no subscription.
     *
     * @param  \DateTimeImmutable  $receivedAt  When it arrived, for a message that says no time.
     */
    public function report(\DateTimeImmutable $receivedAt): ?SubscriptionReport
    {
        $subscription = self::idOf($this->fields, 'subscr_id') ?? self::idOf($this->fields, 'recurring_payment_id');
        if ($subscription === null) {
            return null;
        }
        $type = $this->fields['txn_type'] ?? '';
        $status = $this->fields['payment_status'] ?? null;
        $kind = match (true) {
            in_array($type, self::ENDED, true) => SubscriptionReportKind::Ended,
            in_array($type, self::FAILED, true) => SubscriptionReportKind::PaymentFailed,
            in_array($type, self::PAYMENTS, true) && $status === 'Completed' => SubscriptionReportKind::PaymentReceived,
            in_array($type, self::PAYMENTS, true) && in_array($status, self::FAILED_STATUSES, true) => SubscriptionReportKind::PaymentFailed,
            in_array($status, self::REFUNDED_STATUSES, true) => SubscriptionReportKind::Refunded,
            default => SubscriptionReportKind::Other,
        };
        $payment = $kind === SubscriptionReportKind::Refunded
            ? (self::idOf($this->fields, 'parent_txn_id') ?? self::idOf($this->fields, 'txn_id'))
            : (self::idOf($this->fields, 'txn_id') ?? ($kind === SubscriptionReportKind::PaymentFailed ? self::idOf($this->fields, 'ipn_track_id') : null));
        if ($payment === null && in_array($kind, [SubscriptionReportKind::PaymentReceived, SubscriptionReportKind::PaymentFailed, SubscriptionReportKind::Refunded], true)) {
            $kind = SubscriptionReportKind::Other;
        }
        $currency = $this->fields['mc_currency'] ?? '';
        $gross = $this->fields['mc_gross'] ?? $this->fields['mc_amount3'] ?? $this->fields['amount_per_cycle'] ?? null;
        $payer = $this->fields['payer_email'] ?? null;
        try {
            return new SubscriptionReport(
                $kind,
                $subscription,
                $this->time() ?? $receivedAt,
                $payment,
                $status ?? ($type === '' ? null : self::words($type)),
                $gross === null ? null : PayPalValues::decimal($gross, $currency),
                self::months($this->fields['period3'] ?? null),
                $payer !== null && filter_var($payer, FILTER_VALIDATE_EMAIL) !== false && PaymentFields::isWords($payer) ? strtolower($payer) : null,
            );
        } catch (ProviderNonsense) {
            return new SubscriptionReport(SubscriptionReportKind::Other, $subscription, $this->time() ?? $receivedAt);
        }
    }

    /**
     * What the message is, for the log: its type and status, which carry nothing of the payer.
     */
    public function summary(): string
    {
        $type = self::words($this->fields['txn_type'] ?? '') ?? 'a payment';
        $status = self::words($this->fields['payment_status'] ?? '');

        return "PayPal's legacy notification {$type}".($status === null ? '' : " ({$status})");
    }

    /**
     * When PayPal says it happened: `payment_date`, else `subscr_date`; null when neither reads.
     */
    private function time(): ?\DateTimeImmutable
    {
        foreach (['payment_date', 'subscr_date'] as $name) {
            $value = $this->fields[$name] ?? null;
            if ($value !== null && preg_match('/^\d{2}:\d{2}:\d{2} [A-Z][a-z]{2} \d{1,2}, \d{4} [A-Z]{3,4}$/', $value) === 1) {
                $time = \DateTimeImmutable::createFromFormat(self::TIME_FORMAT, $value);
                if ($time !== false) {
                    return $time;
                }
            }
        }

        return null;
    }

    /**
     * The months in a regular period, `1 M` or `1 Y`; null for days, weeks or nothing.
     *
     * @param  ?string  $period  The period as PayPal writes it.
     */
    private static function months(?string $period): ?int
    {
        if ($period === null || preg_match('/^(\d{1,2}) ([MY])$/', $period, $parts) !== 1 || (int) $parts[1] === 0) {
            return null;
        }
        $months = (int) $parts[1] * ($parts[2] === 'Y' ? 12 : 1);

        return $months <= 120 ? $months : null;
    }

    /**
     * A provider's id among the fields, when it is one.
     *
     * @param  array<string, string>  $fields  The fields.
     * @param  string  $name  The field.
     */
    private static function idOf(array $fields, string $name): ?string
    {
        $value = $fields[$name] ?? null;

        return $value !== null && preg_match('/^[A-Za-z0-9-]{1,64}$/', $value) === 1 ? $value : null;
    }

    /**
     * A short code PayPal gives, when it is one.
     *
     * @param  string  $value  The value.
     */
    private static function words(string $value): ?string
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $value) === 1 ? $value : null;
    }

    /**
     * A value in UTF-8, from the character set PayPal names; null when it cannot be read.
     *
     * @param  string  $value  The value, as sent.
     * @param  string  $charset  The character set.
     */
    private static function utf8(string $value, string $charset): ?string
    {
        if (preg_match('/^utf-?8$/i', $charset) === 1) {
            return mb_check_encoding($value, 'UTF-8') ? $value : null;
        }
        try {
            $converted = mb_convert_encoding($value, 'UTF-8', $charset);
        } catch (\ValueError) {
            return mb_check_encoding($value, 'UTF-8') ? $value : null;
        }

        return is_string($converted) && mb_check_encoding($converted, 'UTF-8') ? $converted : null;
    }
}
