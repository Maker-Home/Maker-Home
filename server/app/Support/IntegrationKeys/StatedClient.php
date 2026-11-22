<?php

declare(strict_types=1);

namespace App\Support\IntegrationKeys;

/**
 * What a program that calls with an integration key says of itself (docs/design.md INT-14, API-22, D38):
 * the first product of its `User-Agent`, a name with a version or a name alone, as `name/1.4.0` writes
 * it, first in the header and ended by a space, a tab or the header's end.
 *
 * The name is at most {@see NAME_LENGTH} characters and the version at most {@see VERSION_LENGTH}, each
 * of the characters a token of HTTP may hold: letters, digits and ``!#$%&'*+-.^_`|~``. A header that is
 * missing, empty, too long in either part or holds any other character there states nothing: that is
 * never an error and never cut short, and the call is answered all the same. It is text a stranger
 * chose: kept and shown as text, and read by no code that announces anything. One thing is decided by it,
 * for hardware that takes releases (HW-15): the version a piece states ends an order to run a release once
 * it is that release's, and an order made records the version it goes back from as the piece last stated
 * it, worked out as the order is made and never from the call that reads what is signed.
 */
final readonly class StatedClient
{
    /** The most characters a name has. */
    public const int NAME_LENGTH = 64;

    /** The most characters a version has. */
    public const int VERSION_LENGTH = 32;

    /** The first product: a name and, after a slash, a version, then a space, a tab or the end. */
    private const string PATTERN = '~\A([0-9A-Za-z!#$%&\'*+\-.^_`|\~]{1,64})(?:/([0-9A-Za-z!#$%&\'*+\-.^_`|\~]{1,32}))?(?:[ \t]|\z)~';

    /**
     * @param  string  $name  The program's name.
     * @param  ?string  $version  Its version; null where it stated none.
     */
    private function __construct(
        public string $name,
        public ?string $version,
    ) {}

    /**
     * What a header states; null where it states nothing that fits.
     *
     * @param  ?string  $userAgent  The `User-Agent` header, exactly as sent; null where none came.
     */
    public static function of(?string $userAgent): ?self
    {
        if ($userAgent === null || preg_match(self::PATTERN, $userAgent, $match) !== 1) {
            return null;
        }
        $version = $match[2] ?? '';

        return new self($match[1], $version === '' ? null : $version);
    }
}
