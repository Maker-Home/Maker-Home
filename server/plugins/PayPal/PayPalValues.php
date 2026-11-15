<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * The few translations between the system's values and PayPal's, in one place: an amount, which PayPal
 * writes as a decimal string in its currency's units ("25.00", or "2500" for a currency it takes in whole
 * units); the system's own reference as PayPal keeps it in `custom_id`; and PayPal's times.
 *
 * The system counts money in the minor units ISO 4217 gives (the ledger's own reading of an amount). PayPal
 * takes three currencies without decimals: the yen, which has no minor unit, and the forint and the New
 * Taiwan dollar, which have two that PayPal does not take. So an amount of those two is sent in whole
 * units, a hundred minor units each, and one with a part of a unit cannot be sent at all.
 *
 * A `custom_id` takes 1 to {@see CUSTOM_ID_MAX_LENGTH} characters, letters, digits and `-_.,` alone, by
 * PayPal's refund reference, and the system's reference may be longer. A colon is written as a comma, and
 * a reference that is longer then is sent as its digest, which is found again by the same digest and is
 * never read back as the system's own reference.
 */
final class PayPalValues
{
    /** The currency PayPal takes in whole units, which has no minor unit. */
    private const array NO_MINOR_UNIT = ['JPY'];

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
        if (in_array($money->currency, self::NO_MINOR_UNIT, true)) {
            return ['currency_code' => $money->currency, 'value' => (string) $money->amount];
        }
        if (in_array($money->currency, self::WHOLE_UNITS_ONLY, true)) {
            return $money->amount % 100 === 0 ? ['currency_code' => $money->currency, 'value' => (string) intdiv($money->amount, 100)] : null;
        }

        return ['currency_code' => $money->currency, 'value' => intdiv($money->amount, 100).'.'.str_pad((string) ($money->amount % 100), 2, '0', STR_PAD_LEFT)];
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
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1 || preg_match('/^-?(\d{1,12})(?:\.(\d{1,2}))?$/', $value, $parts) !== 1) {
            return null;
        }
        $whole = in_array($currency, self::NO_MINOR_UNIT, true) || in_array($currency, self::WHOLE_UNITS_ONLY, true);
        if ($whole && isset($parts[2]) && (int) $parts[2] !== 0) {
            return null;
        }
        if (in_array($currency, self::NO_MINOR_UNIT, true)) {
            return new Money((int) $parts[1], $currency);
        }

        return new Money((int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '0', 2, '0'), $currency);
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
        return is_string($id) && PaymentFields::isCompanyReference($id) ? $id : null;
    }
}
