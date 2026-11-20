<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\Support\Events\EventPictureFile;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/pictures/{eventPictureId}`: an event's picture as the admin's event page
 * draws it (docs/design.md EVT-42, `readManagedEventPicture`), read by the signed-in person's own session,
 * so the server gives any event's picture, a draft's and a private event's among them, to a person it
 * says may see every event, and to nobody else. What it answers is {@see EventPictureFile}'s.
 */
final readonly class ShowEventPicture
{
    /**
     * @param  ApiClient  $api  The API, as the signed-in person.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The picture.
     *
     * @param  string  $eventId  The event.
     * @param  string  $eventPictureId  Its picture.
     */
    public function __invoke(string $eventId, string $eventPictureId): Response
    {
        return EventPictureFile::answer($this->api->readManagedEventPicture($eventId, $eventPictureId));
    }
}
