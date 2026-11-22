<?php

declare(strict_types=1);

namespace App\Support\HardwareReleases;

/**
 * A release's version as the hardware reads it (docs/design.md HW-15): the reader's own rules, ported
 * here so the server and the reader never disagree on which version is higher. A version is numbers with
 * dots, at most {@see MOST_CHARACTERS} characters, such as 0.4.0. Two versions are ordered part by part as
 * numbers, a missing part read as zero, so 0.4 and 0.4.0 are one version. A part too large for an integer
 * is read as the largest one, as the reader reads it. PHP's own `version_compare` orders versions by other
 * rules and is never used for these.
 */
final class ReleaseVersion
{
    /** The most characters a version has, so the hardware's User-Agent carries it whole. */
    public const int MOST_CHARACTERS = 32;

    /** The largest integer as decimal digits, past which a part is read as that integer. */
    private const string LARGEST_PART = '9223372036854775807';

    /**
     * Whether a version is numbers with dots, such as 0.3.0: no part empty, nothing but the digits 0 to 9
     * and dots, and at most {@see MOST_CHARACTERS} characters. Only such a version is signed.
     *
     * @param  string  $version  The version as given.
     */
    public static function numbered(string $version): bool
    {
        return $version !== '' && strlen($version) <= self::MOST_CHARACTERS && preg_match('/\A[0-9]+(?:\.[0-9]+)*\z/', $version) === 1;
    }

    /**
     * Order two numbered versions part by part as numbers, a missing part read as zero.
     *
     * @param  string  $first  A numbered version.
     * @param  string  $second  Another.
     * @return int -1 where the first is lower, 0 where they are one version, 1 where it is higher.
     */
    public static function compare(string $first, string $second): int
    {
        $firstParts = explode('.', $first);
        $secondParts = explode('.', $second);
        for ($at = 0; $at < max(count($firstParts), count($secondParts)); $at++) {
            $order = self::part($firstParts[$at] ?? '0') <=> self::part($secondParts[$at] ?? '0');
            if ($order !== 0) {
                return $order;
            }
        }

        return 0;
    }

    /**
     * The version an order goes back from, the one rule for it: the version a piece stated, as its text
     * stands, where it is numbered and higher than the release's; otherwise none. An empty text, a text that
     * is not numbered, and one not higher are each none.
     *
     * @param  ?string  $stated  The version the piece stated; null where it stated none.
     * @param  string  $version  The release's version.
     */
    public static function backFrom(?string $stated, string $version): ?string
    {
        return $stated !== null && self::numbered($stated) && self::numbered($version) && self::compare($stated, $version) > 0 ? $stated : null;
    }

    /**
     * A numbered version written the one way every version it equals is written: each part as its number
     * with no leading zero, and no zero part at the end. 0.4, 0.4.0 and 00.04 are each `0.4`; 0 and 0.0
     * are `0`. Two versions {@see compare()} calls one are written alike here, and two it orders apart are
     * not, so it is what a release is held unique by.
     *
     * @param  string  $version  A numbered version.
     *
     * @throws \InvalidArgumentException When the version is not numbered.
     */
    public static function comparable(string $version): string
    {
        if (! self::numbered($version)) {
            throw new \InvalidArgumentException('Only a numbered version is compared.');
        }
        $parts = array_map(static fn (string $part): string => (string) self::part($part), explode('.', $version));
        while (count($parts) > 1 && end($parts) === '0') {
            array_pop($parts);
        }

        return implode('.', $parts);
    }

    /**
     * One part as a number, as the reader reads it: a part too large for an integer is the largest
     * integer, and a part that is not digits is zero.
     *
     * @param  string  $part  The part.
     */
    private static function part(string $part): int
    {
        if (preg_match('/\A[0-9]+\z/', $part) !== 1) {
            return 0;
        }
        $digits = ltrim($part, '0');
        if (strlen($digits) > strlen(self::LARGEST_PART) || (strlen($digits) === strlen(self::LARGEST_PART) && strcmp($digits, self::LARGEST_PART) > 0)) {
            return PHP_INT_MAX;
        }

        return (int) $digits;
    }
}
