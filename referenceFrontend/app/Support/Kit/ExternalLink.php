<?php

declare(strict_types=1);

namespace App\Support\Kit;

use Uri\WhatWg\Url;

/**
 * A web address that a page draws as a link to another site (docs/design.md CNT-7), as `<x-external-link>`
 * draws it: a document that is a link, and a class's own links. The address is read by the browsers' own
 * parser, PHP's `Uri\WhatWg\Url`, never by a pattern, so the host shown is the host the browser goes to (a
 * backslash is a slash to a browser). Only an address that parses, whose scheme is http or https, which
 * has a host and no user name or password is drawn as a link; anything else is not one, and the page
 * draws the title as text. The address drawn is the one the parser writes in ASCII. Nothing fetches it.
 *
 *     ExternalLink::of('https://example.org/slides')?->host  // 'example.org'
 */
final readonly class ExternalLink
{
    /** The schemes a link may have. */
    private const array SCHEMES = ['http', 'https'];

    /**
     * @param  string  $address  The whole address, as the parser writes it in ASCII: what the link's `href` holds.
     * @param  string  $host  Its host, in ASCII, as the browser reads it.
     */
    private function __construct(
        public string $address,
        public string $host,
    ) {}

    /**
     * The address read, where it may be drawn as a link.
     *
     * @param  ?string  $address  The address as the API gave it; null for none.
     * @return ?self Null where there is no address, or it is not an http or https address with a host and no user name or password.
     */
    public static function of(?string $address): ?self
    {
        if ($address === null || $address === '') {
            return null;
        }
        $url = Url::parse($address);
        if ($url === null || ! in_array($url->getScheme(), self::SCHEMES, true)) {
            return null;
        }
        $host = $url->getAsciiHost();
        if ($host === null || $host === '' || ($url->getUsername() ?? '') !== '' || ($url->getPassword() ?? '') !== '') {
            return null;
        }

        return new self($url->toAsciiString(), $host);
    }
}
