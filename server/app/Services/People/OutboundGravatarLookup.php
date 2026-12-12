<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\People\GravatarLookup;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The lookup of a picture at Gravatar over the checked call out (docs/design.md MEM-13, SEC-65), by the
 * address the service documents: `https://gravatar.com/avatar/<hash>` with a size of 512 pixels, a 404 in
 * place of a default picture, and the rating suitable for every site. A 200 gives the picture, a 404 says
 * there is none, and anything else, or no answer, is refused, so the run that asked ends.
 */
final readonly class OutboundGravatarLookup implements GravatarLookup
{
    /** The address asked, before the hash. */
    public const string URL = 'https://gravatar.com/avatar/';

    /** What follows the hash: the size, no default picture, and the rating suitable for every site. */
    public const string QUERY = '?s=512&d=404&r=g';

    /**
     * @param  OutboundHttp  $http  The checked call out.
     */
    public function __construct(private OutboundHttp $http) {}

    /**
     * Ask the service.
     *
     * @param  string  $addressHash  The SHA-256, in hex, of the trimmed, lower-cased address.
     */
    #[\Override]
    public function getPicture(string $addressHash): string|Refusal|null
    {
        $response = $this->http->get(self::URL.$addressHash.self::QUERY);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response->failure === null && $response->status === 404) {
            return null;
        }
        if ($response->succeeded() && $response->status === 200 && $response->body !== null) {
            return $response->body;
        }

        return new Refusal(RefusalCode::Unavailable, 'Pictures can\'t be looked up from Gravatar now. Please try again later.', 'Gravatar answered '.($response->status ?? $response->failure ?? 'nothing').'.');
    }
}
