<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionListings;

use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\SessionListings\PreparedListing;

/**
 * What a listing that waits to be posted by hand says, as the API gives it (EVT-38): what a
 * person copies to the place, and the picture they download to post with it.
 */
#[Example(['title' => 'CNC router basics', 'text' => 'Learn to set up and run the CNC router safely. Saturday, 2 PM to 5 PM.', 'link' => 'https://frontend.example.org/sessions/Vc9hM4pQ'])]
final readonly class PreparedSessionListing
{
    /**
     * @param  string  $title  The session's title.
     * @param  string  $text  What the listing says of the session, as plain text.
     * @param  string  $link  The address of the session's page here.
     * @param  ?SessionListingPicture  $picture  The session's picture; left out where the listing carries none.
     */
    public function __construct(
        public string $title,
        public string $text,
        public string $link,
        #[MayBeLeftOut] public ?SessionListingPicture $picture = null,
    ) {}

    /**
     * The answer for what a listing says now.
     *
     * @param  PreparedListing  $prepared  What it says.
     */
    public static function of(PreparedListing $prepared): self
    {
        return new self($prepared->title, $prepared->text, $prepared->link, $prepared->picture === null ? null : SessionListingPicture::of($prepared->picture));
    }
}
