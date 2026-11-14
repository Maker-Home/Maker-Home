<?php

declare(strict_types=1);

namespace Providers\PayPal;

use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * The few translations between the system's values and PayPal's, in one place: an amount, which PayPal
 * writes as a decimal string in its currency's units ("25.00", or "2500" for a currency with no minor
 * unit); the system's own reference as PayPal keeps it in `custom_id`, where a colon is written as a
 * comma, since a refund's `custom_id` takes letters, digits and `-_.,` alone; and PayPal's times.
 */
final class PayPalValues
{
    /** The currencies PayPal documents as having no minor unit. */
    private const array WHOLE_CURRENCIES = ['HUF', 'JPY', 'TWD'];

    /**
     * An amount as PayPal writes it.
     *
     * @param  Money  $money  The amount, in minor units.
     * @return array{currency_code: string, value: string}
     */
    public static function amount(Money $money): array
    {
        if (in_array($money->currency, self::WHOLE_CURRENCIES, true)) {
            return ['currency_code' => $money->currency, 'value' => (string) $money->amount];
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
        if (in_array($currency, self::WHOLE_CURRENCIES, true)) {
            return isset($parts[2]) && (int) $parts[2] !== 0 ? null : new Money((int) $parts[1], $currency);
        }

        return new Money((int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '0', 2, '0'), $currency);
    }

    /**
     * The system's reference as PayPal keeps it in `custom_id`.
     *
     * @param  string  $reference  The system's own id.
     */
    public static function customId(string $reference): string
    {
        return str_replace(':', ',', $reference);
    }

    /**
     * The system's reference from a `custom_id` PayPal gave back; null when it is not one.
     *
     * @param  array<array-key, mixed>|scalar|null  $customId  The value, as decoded.
     */
    public static function reference(mixed $customId): ?string
    {
        if (! is_string($customId)) {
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
     * A provider's id from an answer, when it is one; null otherwise.
     *
     * @param  array<array-key, mixed>|scalar|null  $id  The value, as decoded.
     */
    public static function id(mixed $id): ?string
    {
        return is_string($id) && PaymentFields::isProviderReference($id) ? $id : null;
    }
}
