<?php

declare(strict_types=1);

namespace App\Support\Integrations;

/**
 * The check that keeps card numbers out of the payment contract (docs/design.md PAY-1): no value a
 * payment provider answers or is handed holds what could be a card's number, wherever it sits in a text
 * and whatever breaks it up.
 *
 * A text is read in stretches, each ended by a letter. Within a stretch every mark that is not a digit
 * is a separator and is dropped (a space of any kind, a dash, a dot, a slash, an underscore, a tab), and
 * a digit of any script, such as a full-width one, is read as its value. The digits run on across the
 * separators, and every window of 13 to 19 of them that begins where a group of digits begins and ends
 * where one ends is tried: so a number with its expiry after it, or beside an order's number, is found.
 * A group that starts against a letter is part of an id and begins no window.
 *
 * A window is a card's number when it passes the Luhn check and its first digits and its length are
 * those of a card network ({@see NETWORKS}), so an ordinary numeric id or a timestamp is not refused one
 * time in ten: a millisecond timestamp, and an id beginning 0, 1 or 7, are never a card's number. What it
 * finds is never written anywhere: a caller refuses the value and says only that it held one.
 */
final class PaymentCardDigits
{
    /** The fewest digits a card's number has. */
    private const int FEWEST = 13;

    /** The most digits a card's number has. */
    private const int MOST = 19;

    /**
     * The card networks' first digits and lengths: each row is the lowest and the highest first digits of
     * one range, of one length, and the fewest and the most digits a number of it has.
     *
     * @var list<array{0: string, 1: string, 2: int, 3: int}>
     */
    private const array NETWORKS = [
        ['4', '4', 13, 19],
        ['5', '5', 13, 19],
        ['6', '6', 13, 19],
        ['2200', '2204', 16, 19],
        ['2221', '2720', 16, 16],
        ['300', '305', 14, 19],
        ['3095', '3095', 14, 19],
        ['34', '34', 15, 15],
        ['36', '36', 14, 19],
        ['37', '37', 15, 15],
        ['38', '39', 14, 19],
        ['3528', '3589', 16, 19],
        ['81', '82', 16, 19],
        ['9792', '9792', 16, 16],
    ];

    /**
     * Whether a text holds what could be a card's number.
     *
     * @param  string  $text  The text.
     */
    public static function holdsCardNumber(string $text): bool
    {
        if (preg_match('/\d/', $text) !== 1 && preg_match('/\p{Nd}/u', $text) !== 1) {
            return false;
        }
        foreach (self::stretches($text) as $groups) {
            if (self::stretchHoldsCardNumber($groups)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a payer's entry or a checkout's settings hold what could be a card's number: each key and
     * each value alone, and every value at any depth joined in order, so a number split over the items of
     * a list or over two keys is found. An entry holds text, whole numbers, yes or no, nothing, and lists
     * and maps of them; anything else (a number with a fraction, an object) cannot be read as text, and
     * counts as holding one.
     *
     * @param  array<array-key, mixed>  $values  The structure.
     */
    public static function anyHoldsCardNumber(array $values): bool
    {
        $keys = [];
        $texts = [];
        if (! self::collect($values, $keys, $texts)) {
            return true;
        }
        foreach ($keys as $key) {
            if (self::holdsCardNumber($key)) {
                return true;
            }
        }

        return self::holdsCardNumber(implode(' ', $texts));
    }

    /**
     * Whether a structure holds only what an entry may: text, whole numbers, yes or no, nothing, and lists
     * and maps of them.
     *
     * @param  array<array-key, mixed>  $values  The structure.
     */
    public static function isPlain(array $values): bool
    {
        $keys = [];
        $texts = [];

        return self::collect($values, $keys, $texts);
    }

    /**
     * Gather the keys and the values' texts of a structure, in order; false where it holds something that
     * is not plain.
     *
     * @param  array<array-key, mixed>  $values  The structure.
     * @param  list<string>  $keys  Its keys, so far, a numeric one as its digits, as PHP keeps a key of digits.
     * @param  list<string>  $texts  Its values' texts, so far.
     */
    private static function collect(array $values, array &$keys, array &$texts): bool
    {
        foreach ($values as $key => $value) {
            $keys[] = (string) $key;
            if (is_string($value)) {
                $texts[] = $value;
            } elseif (is_int($value)) {
                $texts[] = (string) $value;
            } elseif (is_array($value)) {
                if (! self::collect($value, $keys, $texts)) {
                    return false;
                }
            } elseif (! is_bool($value) && $value !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * The stretches of a text, each a list of its groups of digits as ASCII digits, with whether each
     * group may begin a window: one that starts against a letter may not.
     *
     * @param  string  $text  The text.
     * @return list<list<array{0: string, 1: bool}>>
     */
    private static function stretches(string $text): array
    {
        $unicode = preg_match('//u', $text) === 1;
        $characters = $unicode ? mb_str_split($text) : str_split($text);
        $stretches = [];
        $groups = [];
        $digits = '';
        $startsFree = true;
        $previousLetter = false;
        foreach ($characters as $character) {
            $digit = self::digitOf($character, $unicode);
            if ($digit !== null) {
                if ($digits === '') {
                    $startsFree = ! $previousLetter;
                }
                $digits .= $digit;
                $previousLetter = false;

                continue;
            }
            if ($digits !== '') {
                $groups[] = [$digits, $startsFree];
                $digits = '';
            }
            $previousLetter = $unicode ? preg_match('/^\p{L}$/u', $character) === 1 : ctype_alpha($character);
            if ($previousLetter && $groups !== []) {
                $stretches[] = $groups;
                $groups = [];
            }
        }
        if ($digits !== '') {
            $groups[] = [$digits, $startsFree];
        }
        if ($groups !== []) {
            $stretches[] = $groups;
        }

        return $stretches;
    }

    /**
     * Whether a stretch's digits hold a card's number in a window that begins where a group begins and
     * ends where a group ends.
     *
     * @param  list<array{0: string, 1: bool}>  $groups  The stretch's groups.
     */
    private static function stretchHoldsCardNumber(array $groups): bool
    {
        foreach ($groups as $first => [, $mayBegin]) {
            if (! $mayBegin) {
                continue;
            }
            $window = '';
            for ($last = $first; $last < count($groups) && strlen($window) < self::MOST; $last++) {
                $window .= $groups[$last][0];
                if (strlen($window) >= self::FEWEST && strlen($window) <= self::MOST && self::isCardNumber($window)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a string of digits is a card's number: a network's first digits and length, and the Luhn check.
     *
     * @param  string  $digits  The digits.
     */
    private static function isCardNumber(string $digits): bool
    {
        $length = strlen($digits);
        foreach (self::NETWORKS as [$lowest, $highest, $fewest, $most]) {
            $first = substr($digits, 0, strlen($lowest));
            if ($length >= $fewest && $length <= $most && strcmp($first, $lowest) >= 0 && strcmp($first, $highest) <= 0) {
                return self::passesLuhn($digits);
            }
        }

        return false;
    }

    /**
     * The ASCII digit a character is, of any script; null for any other character.
     *
     * @param  string  $character  One character.
     * @param  bool  $unicode  Whether the text is UTF-8, so a character may be a digit of another script.
     */
    private static function digitOf(string $character, bool $unicode): ?string
    {
        if (strlen($character) === 1) {
            return ctype_digit($character) ? $character : null;
        }
        if (! $unicode || preg_match('/^\p{Nd}$/u', $character) !== 1) {
            return null;
        }
        // Unicode's digits come in runs of ten, from zero up, so a digit's value is how far it stands from
        // the start of its run of digits, counted in tens.
        $point = mb_ord($character);
        $start = $point;
        while ($start > 0 && preg_match('/^\p{Nd}$/u', (string) mb_chr($start - 1)) === 1) {
            $start--;
        }

        return (string) (($point - $start) % 10);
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
