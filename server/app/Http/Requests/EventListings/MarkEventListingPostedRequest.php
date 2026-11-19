<?php

declare(strict_types=1);

namespace App\Http\Requests\EventListings;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of marking a listing posted by hand (docs/design.md EVT-38): where the listing is at the
 * place, when the person who posted it has its address.
 */
#[Describes('The web address of the listing at the place, where there is one; left out to keep the address known.', field: 'address')]
#[Example(['address' => 'https://listings.example.org/events/sample-listing'])]
final class MarkEventListingPostedRequest extends ApiRequest
{
    /** The most characters an address has. */
    public const int ADDRESS_MAX = 2000;

    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['address' => ['sometimes', 'string', 'url:http,https', 'max:'.self::ADDRESS_MAX]];
    }

    /**
     * The listing's address at the place; null when not sent.
     */
    public function address(): ?string
    {
        $address = $this->validated('address');

        return is_string($address) ? $address : null;
    }
}
