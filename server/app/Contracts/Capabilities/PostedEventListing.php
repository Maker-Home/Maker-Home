<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What a publisher answers for a listing it posted (docs/design.md EVT-13): the place's own id for it, which
 * the core hands back to change or cancel it, and where a person finds it there.
 */
final readonly class PostedEventListing
{
    /**
     * @param  string  $outsideId  The place's own id for the listing.
     * @param  string  $address  The listing's address at the place, a web address a person can open.
     *
     * @throws PluginNonsense When the id is empty or the address is not a web address with a host, so
     *                        that no other type of link reaches a page.
     */
    public function __construct(
        public string $outsideId,
        public string $address,
    ) {
        if (trim($outsideId) === '') {
            throw new PluginNonsense('A posted listing has the place\'s id for it.');
        }
        $scheme = parse_url($address, PHP_URL_SCHEME);
        if (! in_array($scheme, ['https', 'http'], true) || ! is_string(parse_url($address, PHP_URL_HOST))) {
            throw new PluginNonsense('A posted listing has its web address at the place.');
        }
    }
}
