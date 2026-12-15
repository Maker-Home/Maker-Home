<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What a publisher answers for a listing it published (docs/design.md EVT-13): the place's own id for it,
 * which the core hands back to update or unpublish it, and where a person finds it there.
 */
final readonly class PublishedSessionListing
{
    /**
     * @param  string  $externalId  The place's own id for the listing.
     * @param  string  $url  The listing's url at the place, a web address a person can open.
     *
     * @throws PluginNonsense When the id is empty or the url is not a web address with a host, so that no
     *                        other type of link reaches a page.
     */
    public function __construct(
        public string $externalId,
        public string $url,
    ) {
        if (trim($externalId) === '') {
            throw new PluginNonsense('A published listing has the place\'s id for it.');
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (! in_array($scheme, ['https', 'http'], true) || ! is_string(parse_url($url, PHP_URL_HOST))) {
            throw new PluginNonsense('A published listing has its web address at the place.');
        }
    }
}
