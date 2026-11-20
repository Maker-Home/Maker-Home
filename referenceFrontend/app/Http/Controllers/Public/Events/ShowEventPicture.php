<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\Services\Links\LinkApi;
use App\Support\Events\EventPictureFile;
use Illuminate\Http\Response;

/**
 * `GET /events/{eventId}/pictures/{eventPictureId}`: an event's picture as anyone may see it
 * (docs/design.md EVT-42, EVT-38, `readEventPicture`). It is the address the server hands to each place
 * the event is posted, and the one the event's page, its Open Graph tags and the calendar draw, so it is
 * fetched by outside places and by people who are not signed in. It serves nobody in particular: its route
 * stands outside the web group's steps (routes/web/eventPictures.php), so it starts and reads no session
 * and no sign-in, and its one call carries the frontend's key and no person's token, whoever's browser asks
 * ({@see LinkApi::client()} given no token). So it gives only what the public may see, and answers a
 * signed-in admin exactly as a visitor: a draft, a private event, an event for members, an old id and an id
 * that names nothing are all not found alike. An admin sees a draft's picture at the admin's own address,
 * by their own session. What it answers is {@see EventPictureFile}'s.
 */
final readonly class ShowEventPicture
{
    /**
     * The path of an event's picture on the frontend, as its route serves it and as the server builds the
     * address it hands to each place: the event's page, then `/pictures/` and the picture's id.
     *
     * @param  string  $eventId  The event.
     * @param  string  $eventPictureId  Its picture.
     */
    public static function path(string $eventId, string $eventPictureId): string
    {
        return '/events/'.rawurlencode($eventId).'/pictures/'.rawurlencode($eventPictureId);
    }

    /**
     * @param  LinkApi  $api  The API, called with no person's token.
     */
    public function __construct(private LinkApi $api) {}

    /**
     * The picture.
     *
     * @param  string  $eventId  The event.
     * @param  string  $eventPictureId  Its picture.
     */
    public function __invoke(string $eventId, string $eventPictureId): Response
    {
        return EventPictureFile::answer($this->api->client(null)->readEventPicture($eventId, $eventPictureId));
    }
}
