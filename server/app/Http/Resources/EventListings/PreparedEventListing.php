<?php

declare(strict_types=1);

namespace App\Http\Resources\EventListings;

use App\Support\Contract\MayBeLeftOut;
use App\Support\EventListings\PreparedListing;

/**
 * What a listing that waits to be posted by hand says, as the API gives it (docs/design.md EVT-38): what a
 * person copies to the place, and the picture they download to post with it.
 */
final readonly class PreparedEventListing
{
    /**
     * @param  string  $title  The event's title.
     * @param  string  $text  What the listing says of the event, as plain text.
     * @param  string  $link  The address of the event's page here.
     * @param  ?EventListingPicture  $picture  The event's picture; left out where the listing carries none.
     */
    public function __construct(
        public string $title,
        public string $text,
        public string $link,
        #[MayBeLeftOut] public ?EventListingPicture $picture = null,
    ) {}

    /**
     * The answer for what a listing says now.
     *
     * @param  PreparedListing  $prepared  What it says.
     */
    public static function of(PreparedListing $prepared): self
    {
        return new self($prepared->title, $prepared->text, $prepared->link, $prepared->picture === null ? null : EventListingPicture::of($prepared->picture));
    }
}
