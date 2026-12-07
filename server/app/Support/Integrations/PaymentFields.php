<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Support\Memberships\Money;

/**
 * The shapes the payment contract's values are held to (docs/design.md section 8.2, PAY-1), in one place
 * so a request the core builds and an answer a plugin gives are checked alike. Each answers whether a
 * value fits; the value's own constructor says what is thrown when it does not.
 */
final class PaymentFields
{
    /** The fewest characters the system's own reference, or a key, has. */
    public const int REFERENCE_MIN_LENGTH = 16;

    /** The most characters a reference, the system's or the payment company's, has. */
    public const int REFERENCE_MAX_LENGTH = 200;

    /** The most characters of words a plugin gives, such as its payment company's code for a failure. */
    public const int WORDS_MAX_LENGTH = 200;

    /** The most characters an address a payer is sent to has. */
    public const int ADDRESS_MAX_LENGTH = 2048;

    /**
     * Whether a text is the system's own id for something, as the payment company keeps it as its reference, or
     * the key a call is made under: {@see REFERENCE_MIN_LENGTH} to {@see REFERENCE_MAX_LENGTH} letters,
     * digits, dots, dashes, underscores and colons, never digits alone, and holding no card number. It is
     * made from a row's random public id, which is twenty-two characters, so a row's key, a counter, is
     * refused where the request is built and never reaches the payment company (SEC-10).
     *
     * @param  string  $value  The text.
     */
    public static function isReference(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9._:\-]{'.self::REFERENCE_MIN_LENGTH.','.self::REFERENCE_MAX_LENGTH.'}\z/', $value) === 1
            && preg_match('/^\d+\z/', $value) !== 1 && ! PaymentCardDigits::otherText()->holds($value);
    }

    /**
     * Whether a text can be a payment company's own id for something that is not money it moved, or a token it
     * gave: 1 to {@see REFERENCE_MAX_LENGTH} printable characters with no space at either end, holding no
     * card number. A checkout's id, a saved customer's, a subscription's and a page's cursor are held so.
     *
     * @param  string  $value  The text.
     */
    public static function isCompanyReference(string $value): bool
    {
        return self::isCompanyRecordId($value) && ! PaymentCardDigits::otherText()->holds($value);
    }

    /**
     * Whether a text can be the id a payment company gave money it moved: a charge, a hold, a refund, a
     * dispute, a payout or a payment taken outside this system. It is 1 to {@see REFERENCE_MAX_LENGTH}
     * printable characters with no space at either end, and is not held to the card check: the company
     * numbers what it did as it does, a numeric id in a card network's range included, and refusing one
     * would make a charge that was taken nonsense on its call and on every read of it. What a payer
     * enters, a token, a description and a detail stay held to it.
     *
     * @param  string  $value  The text.
     */
    public static function isCompanyRecordId(string $value): bool
    {
        return trim($value) === $value && $value !== '' && mb_strlen($value) <= self::REFERENCE_MAX_LENGTH
            && preg_match('/[\x00-\x1F\x7F]/', $value) === 0;
    }

    /**
     * Whether a text is short words a plugin gives, or none: printable, at most
     * {@see WORDS_MAX_LENGTH} characters, holding no card number.
     *
     * @param  ?string  $value  The text, or none.
     */
    public static function isWords(?string $value): bool
    {
        return $value === null || (trim($value) !== '' && mb_strlen($value) <= self::WORDS_MAX_LENGTH
            && preg_match('/[\x00-\x1F\x7F]/', $value) === 0 && ! PaymentCardDigits::otherText()->holds($value));
    }

    /**
     * Whether a plugin's answer is a list of one type of value and nothing else: what it gives is held
     * at the boundary, whatever its types claim (INT-11).
     *
     * @param  array<array-key, mixed>  $values  What it gave.
     * @param  class-string  $class  The type of value each must be.
     */
    public static function isListOf(array $values, string $class): bool
    {
        if (! array_is_list($values)) {
            return false;
        }
        foreach ($values as $value) {
            if (! $value instanceof $class) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an amount is one the contract carries: a count of minor units not below zero, of a
     * currency named by three capital letters.
     *
     * @param  Money  $money  The amount.
     */
    public static function isAmount(Money $money): bool
    {
        return $money->amount >= 0 && preg_match('/^[A-Z]{3}\z/', $money->currency) === 1;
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
     * Whether a text is an address a payer's browser is sent to: an absolute address with a host, at most
     * {@see ADDRESS_MAX_LENGTH} characters, with no credentials, no space and no backslash in it, since PHP
     * and a browser read a backslash in a host differently. It is HTTPS, or HTTP where the host is
     * `localhost` or ends in `.localhost`, which a browser counts as a secure context and which never
     * leaves the machine.
     *
     * @param  string  $value  The text.
     */
    public static function isAddress(string $value): bool
    {
        $parts = parse_url($value);
        if (strlen($value) > self::ADDRESS_MAX_LENGTH || ! is_array($parts) || ! is_string($parts['host'] ?? null) || $parts['host'] === ''
            || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\x7F\\\\]/', $value) === 1) {
            return false;
        }
        $scheme = $parts['scheme'] ?? null;
        $host = strtolower($parts['host']);

        return $scheme === 'https' || ($scheme === 'http' && ($host === 'localhost' || str_ends_with($host, '.localhost')));
    }
}
