<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\HardwareRelease;

/**
 * The versions of hardware's releases as the hardware orders them (docs/design.md HW-15): digits and dots,
 * 32 characters at most, ordered part by part as numbers, a missing part counting as zero, so 0.4 and 0.4.0
 * are one version. A version a piece states that is not of that shape is no version here, and is never
 * higher or lower than a release's. It decides nothing the server decides: it orders the choices of a form
 * and says which pieces Update all leaves out.
 */
final readonly class ReleaseVersions
{
    /** The longest version. */
    private const int LONGEST = 32;

    /**
     * Whether a version is digits and dots, each part one digit or more.
     *
     * @param  ?string  $version  The version; null for none.
     */
    public static function numbered(?string $version): bool
    {
        return $version !== null && $version !== '' && strlen($version) <= self::LONGEST && preg_match('/\A[0-9]+(\.[0-9]+)*\z/', $version) === 1;
    }

    /**
     * Two numbered versions compared part by part as numbers: below zero where the first is lower, zero
     * where they are one version, above zero where it is higher. Parts are compared as digits, so no part
     * is too long to compare.
     *
     * @param  string  $first  A numbered version.
     * @param  string  $second  Another.
     */
    public static function compare(string $first, string $second): int
    {
        $firsts = explode('.', $first);
        $seconds = explode('.', $second);
        for ($part = 0; $part < max(count($firsts), count($seconds)); $part++) {
            $one = ltrim($firsts[$part] ?? '0', '0');
            $other = ltrim($seconds[$part] ?? '0', '0');
            $order = strlen($one) <=> strlen($other) ?: strcmp($one, $other) <=> 0;
            if ($order !== 0) {
                return $order;
            }
        }

        return 0;
    }

    /**
     * Whether a version a piece states is higher than a release's; false where the piece states none, or
     * one that is not numbered.
     *
     * @param  ?string  $stated  The version the piece states.
     * @param  string  $release  The release's version.
     */
    public static function higher(?string $stated, string $release): bool
    {
        return self::numbered($stated) && self::numbered($release) && self::compare((string) $stated, $release) > 0;
    }

    /**
     * Whether a version a piece states is the release's.
     *
     * @param  ?string  $stated  The version the piece states.
     * @param  string  $release  The release's version.
     */
    public static function same(?string $stated, string $release): bool
    {
        return self::numbered($stated) && self::numbered($release) && self::compare((string) $stated, $release) === 0;
    }

    /**
     * Releases with the highest version first, which a form chooses to start with.
     *
     * @param  list<HardwareRelease>  $releases  The releases.
     * @return list<HardwareRelease>
     */
    public static function newestFirst(array $releases): array
    {
        usort($releases, static fn (HardwareRelease $one, HardwareRelease $other): int => self::numbered($one->version) && self::numbered($other->version)
            ? self::compare($other->version, $one->version)
            : $other->createdAt <=> $one->createdAt);

        return $releases;
    }
}
