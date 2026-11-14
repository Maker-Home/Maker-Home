<?php

declare(strict_types=1);

namespace App\Support\Integrations;

/**
 * The check that keeps card numbers out of the payment contract (docs/design.md PAY-1): no value a
 * payment provider answers or is handed holds a run of digits that could be a card's number, whatever
 * spaces or dashes break it up. A whole run of 13 to 19 digits that passes the Luhn check is taken as
 * one; a longer run, such as a provider's own numeric id, is not, and nor is a run inside letters. A
 * saved method's token, its hints and a payer's entry are all held to it, so a provider that answered a
 * card number would be answering nonsense, and the core never keeps one.
 */
final class PaymentCardDigits
{
    /** The fewest digits a card's number has. */
    private const int FEWEST = 13;

    /** The most digits a card's number has. */
    private const int MOST = 19;

    /**
     * Whether a text holds what could be a card's number.
     *
     * @param  string  $text  The text.
     */
    public static function holdsCardNumber(string $text): bool
    {
        if (preg_match_all('/(?<![A-Za-z0-9])\d[\d \-]*\d(?![A-Za-z0-9])/', $text, $runs) === false) {
            return false;
        }
        foreach ($runs[0] as $run) {
            $digits = (string) preg_replace('/\D/', '', $run);
            if (strlen($digits) >= self::FEWEST && strlen($digits) <= self::MOST && self::passesLuhn($digits)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any text of a structure, keys and values at any depth, holds what could be a card's number.
     *
     * @param  array<array-key, mixed>  $values  The structure.
     */
    public static function anyHoldsCardNumber(array $values): bool
    {
        foreach ($values as $key => $value) {
            if ((is_string($key) && self::holdsCardNumber($key))
                || (is_string($value) && self::holdsCardNumber($value))
                || (is_int($value) && self::holdsCardNumber((string) $value))
                || (is_array($value) && self::anyHoldsCardNumber($value))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a string of digits passes the Luhn check.
     *
     * @param  string  $digits  The digits.
     */
    private static function passesLuhn(string $digits): bool
    {
        $sum = 0;
        $double = false;
        for ($index = strlen($digits) - 1; $index >= 0; $index--) {
            $digit = (int) $digits[$index];
            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
            $double = ! $double;
        }

        return $sum % 10 === 0;
    }
}
