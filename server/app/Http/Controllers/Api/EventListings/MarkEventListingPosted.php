<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventListings;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\EventListings\MarkEventListingPostedRequest;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\EventListings\EventListingRepository;
use App\Services\Events\EventReadResources;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Mark a listing that waits as posted by hand (docs/design.md EVT-38, QUE-3): the place now says what the
 * event says, a cancellation included, from this moment, as whoever manages the event posted it there,
 * with its address there where they have it. It records who marked it: the caller's person, or an
 * integration key that called alone (API-22). A repeat's listing is its run's. A listing that does not
 * wait is left as it stands, and nothing is written, so a repeat of the same press marks it once. An
 * event the caller reads with no listing at the place is answered as not found.
 *
 * A listing is a part of its event: it is marked from the event as the caller read it, with the tag of that
 * read, and answers the event as reading it now gives it to the caller, its listings among them, with its new
 * tag, so a client marks another without reading (API-26). A draft or private event, to a caller who does not
 * read every event, is refused for the permission to view events, before its listing is looked for (SEC-10),
 * since a write takes only what its caller is given.
 */
final readonly class MarkEventListingPosted
{
    /**
     * @param  EventListingRepository  $repository  The listings.
     * @param  EventReadResources  $resources  The event as reading it gives it to the caller.
     * @param  ActedByCaller  $actors  Who marks it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the listing keeps the key.
     */
    public function __construct(
        private EventListingRepository $repository,
        private EventReadResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Mark it.
     *
     * @param  MarkEventListingPostedRequest  $request  Its address.
     * @param  Event  $eventId  The event the path names.
     * @param  InstalledPlugin  $publisherId  The place the path names.
     * @return CalendarEvent|Refusal The event as reading it gives it to the caller now. A refusal with code
     *                               `permissionMissing` naming `events.event.view` where the caller does not
     *                               read the event; `notFound` where it has no listing at the place;
     *                               `unavailable` while its job is sending it to the place.
     */
    public function __invoke(MarkEventListingPostedRequest $request, Event $eventId, InstalledPlugin $publisherId): CalendarEvent|Refusal
    {
        $caller = Caller::of($request);
        if ($this->resources->readable($eventId, $caller) === null) {
            return RecordPermissions::notPermitted($request, Permission::EventsEventView);
        }
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'mark listings posted', ['event_listings.posted_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $listing = $this->repository->atPlace($eventId, $publisherId->id->value);
        if ($listing === null) {
            return StandardRefusals::notFound();
        }

        $marked = $this->repository->markPosted($listing, $by, $request->listingUrl());
        if ($marked instanceof Refusal) {
            return $marked;
        }

        return $this->resources->readable($eventId->refresh(), $caller) ?? RecordPermissions::notPermitted($request, Permission::EventsEventView);
    }
}
