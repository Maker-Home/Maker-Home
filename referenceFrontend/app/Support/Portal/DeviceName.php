<?php

declare(strict_types=1);

namespace App\Support\Portal;

/**
 * A short name for where a person is signed in, as "Firefox on Linux", made from the device the API
 * answers for a sign-in, which is the browser's own identification string as it was sent when the
 * person signed in. It is only how the string is shown: the record is the API's, and nothing is decided
 * from it. A string that names no browser and no system it knows is shown as it came, cut short.
 */
final class DeviceName
{
    /** How many characters of a string it cannot name are shown. */
    public const int LONGEST = 60;

    /** @var array<string, string> The browsers it knows, each by a mark in the string, the first that matches winning. */
    private const array BROWSERS = [
        'Edg/' => 'Edge',
        'EdgA/' => 'Edge',
        'EdgiOS/' => 'Edge',
        'OPR/' => 'Opera',
        'SamsungBrowser/' => 'Samsung Internet',
        'FxiOS/' => 'Firefox',
        'Firefox/' => 'Firefox',
        'CriOS/' => 'Chrome',
        'Chrome/' => 'Chrome',
        'Safari/' => 'Safari',
    ];

    /** @var array<string, string> The systems it knows, each by a mark in the string, the first that matches winning. */
    private const array SYSTEMS = [
        'iPhone' => 'iPhone',
        'iPad' => 'iPad',
        'Android' => 'Android',
        'CrOS' => 'ChromeOS',
        'Windows' => 'Windows',
        'Macintosh' => 'Mac',
        'Mac OS X' => 'Mac',
        'Linux' => 'Linux',
    ];

    /**
     * The name to show.
     *
     * @param  string  $device  The device as the API answers it.
     */
    public static function of(string $device): string
    {
        $browser = self::firstMarked($device, self::BROWSERS);
        $system = self::firstMarked($device, self::SYSTEMS);
        if ($browser !== null && $system !== null) {
            return $browser.' on '.$system;
        }
        if ($browser !== null || $system !== null) {
            return (string) ($browser ?? $system);
        }
        $shown = trim($device);
        if ($shown === '') {
            return 'Unknown browser';
        }

        return mb_strlen($shown) > self::LONGEST ? rtrim(mb_substr($shown, 0, self::LONGEST - 1)).'…' : $shown;
    }

    /**
     * The name of the first mark the string holds.
     *
     * @param  string  $device  The string.
     * @param  array<string, string>  $marks  Each mark and its name, in the order they are tried.
     * @return ?string Null where it holds none.
     */
    private static function firstMarked(string $device, array $marks): ?string
    {
        foreach ($marks as $mark => $name) {
            if (str_contains($device, $mark)) {
                return $name;
            }
        }

        return null;
    }
}
