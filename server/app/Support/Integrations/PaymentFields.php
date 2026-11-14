<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Support\Memberships\Money;

/**
 * The shapes the payment contract's values are held to (docs/design.md section 8.2, PAY-1), in one place
 * so a request the core builds and an answer a provider gives are checked alike. Each answers whether a
 * value fits; the value's own constructor says what is thrown when it does not.
 */
final class PaymentFields
{
    /** The most characters a reference, the system's or the provider's, has. */
    public const int REFERENCE_MAX_LENGTH = 200;

    /** The most characters of words a provider gives, such as its code for a failure. */
    public const int WORDS_MAX_LENGTH = 200;

    /** The most characters an address a payer is sent to has. */
    public const int ADDRESS_MAX_LENGTH = 2048;

    /**
     * Whether a text is the system's own id for something, as the provider keeps it as its reference:
     * 1 to {@see REFERENCE_MAX_LENGTH} letters, digits, dots, dashes, underscores and colons.
     *
     * @param  string  $value  The text.
     */
    public static function isReference(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9._:\-]{1,'.self::REFERENCE_MAX_LENGTH.'}$/', $value) === 1;
    }

    /**
     * Whether a text can be a provider's own id for something, or a token it gave: 1 to
     * {@see REFERENCE_MAX_LENGTH} printable characters with no space at either end, holding no card number.
     *
     * @param  string  $value  The text.
     */
    public static function isProviderReference(string $value): bool
    {
        return trim($value) === $value && $value !== '' && mb_strlen($value) <= self::REFERENCE_MAX_LENGTH
            && preg_match('/[\x00-\x1F\x7F]/', $value) === 0 && ! PaymentCardDigits::holdsCardNumber($value);
    }

    /**
     * Whether a text is short words a provider gives, or none: printable, at most
     * {@see WORDS_MAX_LENGTH} characters, holding no card number.
     *
     * @param  ?string  $value  The text, or none.
     */
    public static function isWords(?string $value): bool
    {
        return $value === null || (trim($value) !== '' && mb_strlen($value) <= self::WORDS_MAX_LENGTH
            && preg_match('/[\x00-\x1F\x7F]/', $value) === 0 && ! PaymentCardDigits::holdsCardNumber($value));
    }

    /**
     * Whether an amount is one the contract carries: a count of minor units not below zero, of a
     * currency named by three capital letters.
     *
     * @param  Money  $money  The amount.
     */
    public static function isAmount(Money $money): bool
    {
        return $money->amount >= 0 && preg_match('/^[A-Z]{3}$/', $money->currency) === 1;
    }

    /**
     * Whether two amounts are the same.
     *
     * @param  Money  $one  One.
     * @param  Money  $other  The other.
     */
    public static function same(Money $one, Money $other): bool
    {
        return $one->amount === $other->amount && $one->currency === $other->currency;
    }

    /**
     * Whether a text is an address a payer's browser is sent to: an absolute HTTPS address with a host,
     * at most {@see ADDRESS_MAX_LENGTH} characters, and no credentials in it.
     *
     * @param  string  $value  The text.
     */
    public static function isAddress(string $value): bool
    {
        $parts = parse_url($value);

        return strlen($value) <= self::ADDRESS_MAX_LENGTH && is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && is_string($parts['host'] ?? null) && $parts['host'] !== '' && ! isset($parts['user']) && ! isset($parts['pass'])
            && preg_match('/[\x00-\x20\x7F]/', $value) === 0;
    }
}
