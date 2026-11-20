<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Events;

use App\ApiClient\ApiClient;
use App\Http\Controllers\Public\Events\ShowEventPicture as ShowPublicEventPicture;
use App\Services\SignIn\SignedInSession;
use App\Support\Events\EventPictureFile;
use Illuminate\Http\Response;

/**
 * `GET /portal/events/{eventId}/pictures/{eventPictureId}`: an event's picture as a signed-in person's
 * pages draw it (docs/design.md EVT-42, `readEventPicture`), read by that person's own session, so the
 * server gives it to exactly those who read the event whole: a member is given the picture of an event
 * for members, which the address anyone may fetch ({@see ShowPublicEventPicture}) gives nobody. A browser
 * with nobody signed in is answered not found, and asks the API nothing, so this address never reads as
 * nobody. What it answers is {@see EventPictureFile}'s; served to a signed-in person, it is kept by
 * nothing (App\Http\Middleware\MarkNoStore).
 */
final readonly class ShowEventPicture
{
    /**
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  ApiClient  $api  The API, as the signed-in person.
     */
    public function __construct(
        private SignedInSession $session,
        private ApiClient $api,
    ) {}

    /**
     * The path of an event's picture at this address.
     *
     * @param  string  $eventId  The event.
     * @param  string  $eventPictureId  Its picture.
     */
    public static function path(string $eventId, string $eventPictureId): string
    {
        return '/portal/events/'.rawurlencode($eventId).'/pictures/'.rawurlencode($eventPictureId);
    }

    /**
     * The picture.
     *
     * @param  string  $eventId  The event.
     * @param  string  $eventPictureId  Its picture.
     */
    public function __invoke(string $eventId, string $eventPictureId): Response
    {
        if (! $this->session->isSignedIn()) {
            return new Response('', 404, ['Cache-Control' => EventPictureFile::NOT_KEPT, 'X-Content-Type-Options' => 'nosniff']);
        }

        return EventPictureFile::answer($this->api->readEventPicture($eventId, $eventPictureId));
    }
}
