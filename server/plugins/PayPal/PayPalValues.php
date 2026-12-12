<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;
use App\Support\Money\Currencies;

/**
 * The few translations between the system's values and PayPal's, in one place: an amount, which PayPal
 * writes as a decimal string in its currency's units ("25.00", or "2500" for a currency it takes in whole
 * units); the system's own reference as PayPal keeps it in `custom_id`; and PayPal's times.
 *
 * The system counts money in the minor units ISO 4217 gives, as many decimals as {@see Currencies::decimals()}
 * says, and PayPal writes an amount with those decimals: none for the yen. The forint and the New Taiwan
 * dollar have two that PayPal does not take, so an amount of those two is sent in whole units, and one with
 * a part of a unit cannot be sent at all.
 *
 * A `custom_id` takes 1 to {@see CUSTOM_ID_MAX_LENGTH} characters, letters, digits and `-_.,` alone, by
 * PayPal's refund reference, and the system's reference may be longer. A colon is written as a comma, and
 * a reference that is longer then is sent as its digest, which is found again by the same digest and is
 * never read back as the system's own reference.
 */
final class PayPalValues
{
    /** The currencies PayPal takes in whole units though they have two decimals. */
    private const array WHOLE_UNITS_ONLY = ['HUF', 'TWD'];

    /** The most characters PayPal keeps of a `custom_id`. */
    public const int CUSTOM_ID_MAX_LENGTH = 127;

    /** What starts a `custom_id` that is a reference's digest. */
    private const string DIGEST_MARK = 'sha256.';

    /**
     * An amount as PayPal writes it.
     *
     * @param  Money  $money  The amount, in minor units.
     * @return ?array{currency_code: string, value: string} Null for an amount PayPal cannot be sent: a
     *                                                      part of a unit of a currency it takes in whole units.
     */
    public static function amount(Money $money): ?array
    {
        $decimals = Currencies::decimals($money->currency);
        // The digits of the minor units, at least one before the point, so the point is placed by counting.
        $digits = str_pad((string) abs($money->amount), $decimals + 1, '0', STR_PAD_LEFT);
        $sign = $money->amount < 0 ? '-' : '';
        if ($decimals === 0) {
            return ['currency_code' => $money->currency, 'value' => $sign.$digits];
        }
        if (in_array($money->currency, self::WHOLE_UNITS_ONLY, true)) {
            return str_ends_with($digits, str_repeat('0', $decimals)) ? ['currency_code' => $money->currency, 'value' => $sign.substr($digits, 0, -$decimals)] : null;
        }

        return ['currency_code' => $money->currency, 'value' => $sign.substr($digits, 0, -$decimals).'.'.substr($digits, -$decimals)];
    }

    /**
     * An amount PayPal wrote, in minor units; null when it is not an amount PayPal writes.
     *
     * @param  array<array-key, mixed>|scalar|null  $amount  PayPal's `{currency_code, value}`, as decoded.
     */
    public static function money(mixed $amount): ?Money
    {
        if (! is_array($amount) || ! is_string($amount['currency_code'] ?? null) || ! is_string($amount['value'] ?? null)) {
            return null;
        }

        return self::decimal($amount['value'], $amount['currency_code']);
    }

    /**
     * A decimal amount in a currency, in minor units, its sign dropped; null when it is not one.
     *
     * @param  string  $value  The amount, such as "25.00" or "-25.00".
     * @param  string  $currency  The currency's code.
     */
    public static function decimal(string $value, string $currency): ?Money
    {
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            return null;
        }
        $decimals = Currencies::decimals($currency);
        // A currency PayPal takes in whole units may still be written with a point and noughts.
        if (preg_match('/^-?(\d{1,12})(?:\.(\d{1,'.max(2, $decimals).'}))?$/', $value, $parts) !== 1) {
            return null;
        }
        $fraction = $parts[2] ?? '';
        $whole = $decimals === 0 || in_array($currency, self::WHOLE_UNITS_ONLY, true);
        if (($whole && trim($fraction, '0') !== '') || strlen(rtrim($fraction, '0')) > $decimals) {
            return null;
        }

        return new Money((int) ($parts[1].str_pad(substr($fraction, 0, $decimals), $decimals, '0')), $currency);
    }

    /**
     * The system's reference as PayPal keeps it in `custom_id`: itself with a colon written as a comma,
     * or its digest when that is longer than PayPal keeps.
     *
     * @param  string  $reference  The system's own id.
     */
    public static function customId(string $reference): string
    {
        $kept = str_replace(':', ',', $reference);
        if (strlen($kept) <= self::CUSTOM_ID_MAX_LENGTH) {
            return $kept;
        }

        return self::DIGEST_MARK.rtrim(strtr(base64_encode(hash('sha256', $reference, true)), '+/', '-.'), '=');
    }

    /**
     * Whether a `custom_id` PayPal gave back keeps a reference.
     *
     * @param  array<array-key, mixed>|scalar|null  $customId  The value, as decoded.
     * @param  string  $reference  The system's own id.
     */
    public static function keeps(mixed $customId, string $reference): bool
    {
        return is_string($customId) && hash_equals(self::customId($reference), $customId);
    }

    /**
     * The system's reference from a `custom_id` PayPal gave back; null when it is not one, a digest
     * among them, which names no reference that can be read.
     *
     * @param  array<array-key, mixed>|scalar|null  $customId  The value, as decoded.
     */
    public static function reference(mixed $customId): ?string
    {
        if (! is_string($customId) || str_starts_with($customId, self::DIGEST_MARK)) {
            return null;
        }
        $reference = str_replace(',', ':', $customId);

        return PaymentFields::isReference($reference) ? $reference : null;
    }

    /**
     * A time PayPal's REST API wrote, in ISO 8601; null when it is not one.
     *
     * @param  array<array-key, mixed>|scalar|null  $time  The value, as decoded.
     */
    public static function time(mixed $time): ?\DateTimeImmutable
    {
        if (! is_string($time) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $time) !== 1) {
            return null;
        }
        try {
            return new \DateTimeImmutable($time);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * One of PayPal's ids from an answer, when it is one; null otherwise.
     *
     * @param  array<array-key, mixed>|scalar|null  $id  The value, as decoded.
     */
    public static function id(mixed $id): ?string
    {
        return is_string($id) && PaymentFields::isProviderReference($id) ? $id : null;
    }
}
