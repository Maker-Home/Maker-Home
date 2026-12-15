<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionListings;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of marking a listing posted by hand (docs/design.md EVT-38): where the listing is at the
 * place, when the person who posted it has its URL.
 */
#[Describes('The URL of the listing at the place, where there is one; left out to keep the URL known.', field: 'url')]
#[Example(['url' => 'https://listings.example.org/sessions/sample-listing'])]
final class MarkSessionListingPostedRequest extends ApiRequest
{
    /** The most characters a URL has. */
    public const int URL_MAX = 2000;

    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['url' => ['sometimes', 'string', 'url:http,https', 'max:'.self::URL_MAX]];
    }

    /**
     * The listing's URL at the place; null when not sent.
     */
    public function listingUrl(): ?string
    {
        $url = $this->validated('url');

        return is_string($url) ? $url : null;
    }
}
