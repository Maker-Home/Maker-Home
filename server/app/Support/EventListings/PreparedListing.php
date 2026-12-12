<?php

declare(strict_types=1);

namespace App\Support\EventListings;

use App\Contracts\Capabilities\EventListingMeeting;
use App\Contracts\Capabilities\EventListingPicture;
use App\Contracts\Capabilities\EventListingRequest;
use App\Enums\Events\EventRegistration;

/**
 * What a listing of an event says now (docs/design.md EVT-13, EVT-38, EVT-2), as a visitor reads the
 * event, with the digest of exactly that. Nothing of a person is in it.
 */
final readonly class PreparedListing
{
    /**
     * @param  string  $title  The event's title.
     * @param  string  $text  What the listing says of the event, as plain text.
     * @param  string  $link  The address of the event's page here.
     * @param  list<EventListingMeeting>  $meetings  The meetings it names, in time order.
     * @param  string  $location  Where it is, in words; empty where a visitor is not told.
     * @param  EventRegistration  $registration  How a person comes.
     * @param  string  $digest  The digest of all of the above, the picture by its id.
     * @param  ?EventListingPicture  $picture  The event's picture; null for none, and where a visitor is not
     *                                         given it.
     */
    public function __construct(
        public string $title,
        public string $text,
        public string $link,
        public array $meetings,
        public string $location,
        public EventRegistration $registration,
        public string $digest,
        public ?EventListingPicture $picture = null,
    ) {}

    /**
     * The request a publisher is handed for one call.
     *
     * @param  string  $idempotencyKey  The call's key, made from the listing it serves.
     */
    public function request(string $idempotencyKey): EventListingRequest
    {
        return new EventListingRequest($idempotencyKey, $this->title, $this->text, $this->link, $this->meetings, $this->location, $this->registration, $this->picture);
    }
}
