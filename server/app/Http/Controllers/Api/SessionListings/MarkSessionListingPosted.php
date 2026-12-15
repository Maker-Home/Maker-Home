<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionListings;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\SessionListings\MarkSessionListingPostedRequest;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Permissions\RecordPermissions;
use App\Services\SessionListings\SessionListingRepository;
use App\Services\Sessions\SessionReadResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Mark a listing that waits as posted by hand (docs/design.md EVT-38, QUE-3): the place now says what the
 * session says, a cancellation included, from this moment, as whoever manages the session posted it there,
 * with its address there where they have it. It records who marked it: the caller's person, or an
 * integration key that called alone (API-22). A repeat's listing is its run's. A listing that does not
 * wait is left as it stands, and nothing is written, so a repeat of the same press marks it once. A
 * session the caller reads with no listing at the place is answered as not found.
 *
 * A listing is a part of its session: it is marked from the session as the caller read it, with the tag of that
 * read, and answers the session as reading it now gives it to the caller, its listings among them, with its new
 * tag, so a client marks another without reading (API-26). A draft or private session, to a caller who does not
 * read every session, is refused for the permission to view events, before its listing is looked for (SEC-10),
 * since a write takes only what its caller is given.
 */
final readonly class MarkSessionListingPosted
{
    /**
     * @param  SessionListingRepository  $repository  The listings.
     * @param  SessionReadResources  $resources  The session as reading it gives it to the caller.
     * @param  ActedByCaller  $actors  Who marks it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the listing keeps the key.
     */
    public function __construct(
        private SessionListingRepository $repository,
        private SessionReadResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Mark it.
     *
     * @param  MarkSessionListingPostedRequest  $request  Its address.
     * @param  Session  $sessionId  The session the path names.
     * @param  InstalledPlugin  $publisherId  The place the path names.
     * @return SessionResource|Refusal The session as reading it gives it to the caller now. A refusal with code
     *                                 `permissionMissing` naming `events.session.view` where the caller does not
     *                                 read the session; `notFound` where it has no listing at the place;
     *                                 `unavailable` while its job is sending it to the place.
     */
    public function __invoke(MarkSessionListingPostedRequest $request, Session $sessionId, InstalledPlugin $publisherId): SessionResource|Refusal
    {
        $caller = Caller::of($request);
        if ($this->resources->readable($sessionId, $caller) === null) {
            return RecordPermissions::notPermitted($request, Permission::EventsSessionView);
        }
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'mark listings posted', ['session_listings.posted_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $listing = $this->repository->atPlace($sessionId, $publisherId->id->value);
        if ($listing === null) {
            return StandardRefusals::notFound();
        }

        $marked = $this->repository->markPosted($listing, $by, $request->listingUrl());
        if ($marked instanceof Refusal) {
            return $marked;
        }

        return $this->resources->readable($sessionId->refresh(), $caller) ?? RecordPermissions::notPermitted($request, Permission::EventsSessionView);
    }
}
