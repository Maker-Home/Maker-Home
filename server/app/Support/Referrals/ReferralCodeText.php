<?php

declare(strict_types=1);

namespace App\Support\Referrals;

use App\Contracts\RandomSource;

/**
 * How a referral code is written (docs/design.md REF-1, SEC-10): eight characters of Crockford's base32,
 * forty random bits from the system's random source, so it is no counter and tells nothing of its member.
 * It is read without regard to case, and Crockford's look-alike letters read as their digits: I and L as 1,
 * O as 0. Spaces and hyphens a person types between groups are not part of it.
 */
final readonly class ReferralCodeText
{
    /** The characters of Crockford's base32, in their order. */
    private const string ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** How many characters a code has. */
    public const int LENGTH = 8;

    /** How many random bytes make a code: forty bits, five to each character. */
    private const int BYTES = 5;

    /**
     * A new code, from the random source.
     *
     * @param  RandomSource  $random  The system's random source.
     */
    public static function make(RandomSource $random): string
    {
        $bits = '';
        foreach (str_split($random->bytes(self::BYTES)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $code = '';
        foreach (str_split($bits, 5) as $group) {
            $code .= self::ALPHABET[(int) bindec($group)];
        }

        return $code;
    }

    /**
     * A code as typed, in the one form it is kept in; null where it cannot be a code, so nothing is looked up.
     *
     * @param  string  $typed  What was typed or carried by a link.
     */
    public static function normalized(string $typed): ?string
    {
        $code = strtr(strtoupper(str_replace([' ', '-'], '', $typed)), ['I' => '1', 'L' => '1', 'O' => '0']);

        return strlen($code) === self::LENGTH && strspn($code, self::ALPHABET) === self::LENGTH ? $code : null;
    }
}
