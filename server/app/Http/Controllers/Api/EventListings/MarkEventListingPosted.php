<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventListings;

use App\Http\Requests\EventListings\MarkEventListingPostedRequest;
use App\Http\Resources\EventListings\EventListing;
use App\Models\Events\Event;
use App\Services\EventListings\EventListingAnswers;
use App\Services\EventListings\EventListingBook;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Mark a listing that waits as posted by hand (docs/design.md EVT-38, QUE-3): the place now says what the
 * event says, a cancellation included, from this moment, as whoever manages the event posted it there,
 * with its address there where they have it. It records who marked it: the caller's person, or an
 * integration key that called alone (API-22). A repeat's listing is its run's. A listing that does not
 * wait is answered as it stands, and nothing is written, so a repeat of the same press marks it once. An
 * event with no listing at the place is answered as not found.
 */
final readonly class MarkEventListingPosted
{
    /**
     * @param  EventListingBook  $book  The listings.
     * @param  EventListingAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who marks it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the listing keeps the key.
     */
    public function __construct(
        private EventListingBook $book,
        private EventListingAnswers $answers,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Mark it.
     *
     * @param  MarkEventListingPostedRequest  $request  Its address.
     * @param  Event  $eventId  The event the path names.
     * @param  InstalledPlugin  $publisherId  The place the path names.
     * @return EventListing|Refusal A refusal with code `notFound` where the event has no listing at the place;
     *                              `unavailable` while its job is sending it to the place.
     */
    public function __invoke(MarkEventListingPostedRequest $request, Event $eventId, InstalledPlugin $publisherId): EventListing|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'mark listings posted', ['event_listings.posted_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $listing = $this->book->atPlace($eventId, $publisherId->id->value);
        if ($listing === null) {
            return StandardRefusals::notFound();
        }

        $marked = $this->book->markPosted($listing, $by, $request->address());

        return $marked instanceof Refusal ? $marked : $this->answers->of($marked);
    }
}
