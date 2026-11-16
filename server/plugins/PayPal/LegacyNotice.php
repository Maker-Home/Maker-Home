<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Enums\Integrations\SubscriptionReportType;
use App\Support\Integrations\PaymentFields;

/**
 * One of PayPal's legacy notifications about a subscription it runs itself (docs/design.md section 8.8,
 * PAY-54, PAY-56), read from its form-encoded body as PayPal's variables reference gives it. It carries
 * no signature, so nothing here is believed until PayPal has confirmed the message ({@see
 * LegacyConfirmation}); before that only the record it says it is about is read, to order and hold it.
 *
 * The body is split into its pairs here, by hand, and never by PHP's own parser, which stops at its limit
 * of variables, keeps the last of a name sent twice and rewrites a name that holds a dot, a space or a
 * bracket. What PayPal's check reads of such a body is not documented, so a body that names a variable
 * twice, or names one PHP would rewrite, is not one of PayPal's and is refused before PayPal is asked: what
 * is read here is then what PayPal confirmed. A value is kept as it was sent. Only values of a plain form
 * are read from it (ids, codes, amounts, times, an address), none of which depends on the character set
 * `charset` names, so none is converted.
 *
 * The record is the subscription, `subscr_id` or, for a recurring payments profile, `recurring_payment_id`,
 * so a subscription's messages are worked in order; a message that names neither is about its payment
 * (`parent_txn_id`, else `txn_id`). The sender's id for a message, which sets aside one posted again (PAY-54
 * step 4), is the payment's id with its status where it names both, and otherwise its type, its
 * subscription and a digest of its body, since PayPal confirms a message only byte for byte
 * ({@see senderCallId()}).
 *
 * What it reports, in the system's terms. A message that names a payment (`txn_id`) is judged by its
 * `payment_status`, whatever its type, so a payment of a type the plugin does not list is never lost:
 * `Completed` is a payment received; `Denied`, `Failed`, `Voided` or `Expired` a payment failed;
 * `Refunded` or `Reversed` a refund, of the payment `parent_txn_id` names, carrying the refund's own id
 * so two refunds of one payment are told apart. Otherwise the type says it: `subscr_failed`,
 * `recurring_payment_failed` and `recurring_payment_skipped` a payment failed; `subscr_cancel`,
 * `subscr_eot`, `recurring_payment_profile_cancel`, `recurring_payment_expired` and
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

    /** The statuses of a payment that failed. */
    private const array FAILED_STATUSES = ['Denied', 'Failed', 'Voided', 'Expired'];

    /** The statuses of a payment given back. */
    private const array REFUNDED_STATUSES = ['Refunded', 'Reversed'];

    /** How PayPal writes a time. */
    private const string TIME_FORMAT = 'H:i:s M j, Y T';

    /** The largest body read as a legacy notification. */
    private const int MAX_BYTES = 20_000;

    /** The characters PHP rewrites in a variable's name, as its parser reads a form. */
    private const string REWRITTEN = ' .[';

    /**
     * @param  array<string, string>  $fields  The message's variables, decoded, by name.
     * @param  string  $recordKey  The record it is about.
     * @param  string  $digest  A digest of the body as it came, in base64url.
     */
    private function __construct(
        private array $fields,
        public string $recordKey,
        private string $digest,
    ) {}

    /**
     * Read a message's body.
     *
     * @param  string  $body  The body, as it arrived.
     * @return self|string The message; why it is not one of PayPal's, in words that carry nothing of it.
     */
    public static function read(#[\SensitiveParameter] string $body): self|string
    {
        if ($body === '' || strlen($body) > self::MAX_BYTES) {
            return 'The call is not a legacy notification of PayPal\'s.';
        }
        $fields = [];
        $names = [];
        foreach (explode('&', $body) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = [...explode('=', $pair, 2), ''];
            $name = urldecode($name);
            if (isset($names[$name])) {
                return 'The call names a variable twice, which PayPal\'s legacy notifications do not.';
            }
            if (strpbrk($name, self::REWRITTEN) !== false) {
                return 'The call names a variable PHP would read under another name, which PayPal\'s legacy notifications do not.';
            }
            $names[$name] = true;
            if (preg_match('/^[a-z0-9_]{1,64}$/', $name) === 1) {
                $fields[$name] = urldecode($value);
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

        return new self($fields, $key ?? 'legacyNotification', rtrim(strtr(base64_encode(hash('sha256', $body, true)), '+/', '-_'), '='));
    }

    /**
     * The sender's id for the message, the same each time PayPal posts it (PAY-54 step 4): a payment's id
     * with its status, since PayPal warns that the id alone may come more than once; for a message that
     * names no payment with a status, as a subscription's own events do not, its type, its subscription
     * and a digest of its body.
     */
    public function senderCallId(): string
    {
        $payment = self::idOf($this->fields, 'txn_id');
        $status = self::words($this->fields['payment_status'] ?? '');
        if ($payment !== null && $status !== null) {
            return 'payment:'.$payment.':'.$status;
        }
        $subscription = self::idOf($this->fields, 'subscr_id') ?? self::idOf($this->fields, 'recurring_payment_id') ?? '';

        return 'notice:'.(self::words($this->fields['txn_type'] ?? '') ?? 'payment').':'.$subscription.':'.$this->digest;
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
     * Whether the message says it comes from PayPal's sandbox: `test_ipn` is 1, as PayPal's variables
     * reference gives it for a message directed to the sandbox.
     */
    public function isSandbox(): bool
    {
        return ($this->fields['test_ipn'] ?? null) === '1';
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
        $paid = self::idOf($this->fields, 'txn_id') !== null;
        $reportType = match (true) {
            $paid && $status === 'Completed' => SubscriptionReportType::PaymentReceived,
            $paid && in_array($status, self::FAILED_STATUSES, true) => SubscriptionReportType::PaymentFailed,
            in_array($status, self::REFUNDED_STATUSES, true) => SubscriptionReportType::Refunded,
            in_array($type, self::ENDED, true) => SubscriptionReportType::Ended,
            in_array($type, self::FAILED, true) => SubscriptionReportType::PaymentFailed,
            default => SubscriptionReportType::Other,
        };
        $payment = $reportType === SubscriptionReportType::Refunded
            ? (self::idOf($this->fields, 'parent_txn_id') ?? self::idOf($this->fields, 'txn_id'))
            : (self::idOf($this->fields, 'txn_id') ?? ($reportType === SubscriptionReportType::PaymentFailed ? self::idOf($this->fields, 'ipn_track_id') : null));
        $refund = $reportType === SubscriptionReportType::Refunded && self::idOf($this->fields, 'parent_txn_id') !== null ? self::idOf($this->fields, 'txn_id') : null;
        if ($payment === null && in_array($reportType, [SubscriptionReportType::PaymentReceived, SubscriptionReportType::PaymentFailed, SubscriptionReportType::Refunded], true)) {
            $reportType = SubscriptionReportType::Other;
        }
        $currency = $this->fields['mc_currency'] ?? '';
        $gross = $this->fields['mc_gross'] ?? $this->fields['mc_amount3'] ?? $this->fields['amount_per_cycle'] ?? null;
        $payer = $this->fields['payer_email'] ?? null;
        try {
            return new SubscriptionReport(
                $reportType,
                $subscription,
                $this->time() ?? $receivedAt,
                $payment,
                ($status === null ? null : self::words($status)) ?? self::words($type),
                $gross === null ? null : PayPalValues::decimal($gross, $currency),
                self::months($this->fields['period3'] ?? null),
                $payer !== null && filter_var($payer, FILTER_VALIDATE_EMAIL) !== false && PaymentFields::isWords($payer) ? strtolower($payer) : null,
                $refund,
            );
        } catch (PluginNonsense) {
            return new SubscriptionReport(SubscriptionReportType::Other, $subscription, $this->time() ?? $receivedAt);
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
     * One of PayPal's ids among the fields, when it is one.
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
}
