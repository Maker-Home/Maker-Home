<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\EventAudience;
use App\ApiClient\EventPicture;
use App\Http\Controllers\Portal\Events\ShowEventPicture as ShowPersonsEventPicture;
use App\Http\Controllers\Public\Events\ShowEventPicture;

/**
 * An event's picture as the event's page and the calendar draw it (docs/design.md EVT-42), and the address
 * it is drawn from. For a signed-in person it is the address read by their own session
 * ({@see ShowPersonsEventPicture}), so every picture the server answers them is drawn, a member's event
 * for members among them. For a visitor, and in the Open Graph tags, it is the address anyone may fetch
 * ({@see ShowEventPicture}), which reads as nobody and gives the picture of an event open to everyone and
 * nothing else, so an event for members draws none there. An event answered in its short form, or to a
 * walk-in code, carries no picture.
 */
final readonly class ShownEventPicture
{
    /**
     * @param  EventPicture  $picture  The picture, as the API answers it.
     * @param  string  $path  Its address on the frontend, a path.
     */
    private function __construct(
        public EventPicture $picture,
        public string $path,
    ) {}

    /**
     * The picture to draw for an event; null for none.
     *
     * @param  CalendarEvent  $event  The event, as the calendar or readEvent answered it.
     * @param  bool  $bySession  Whether it is drawn for a signed-in person, from the address read by their session;
     *                           false for a visitor and for the Open Graph tags.
     */
    public static function of(CalendarEvent $event, bool $bySession): ?self
    {
        if ($event->picture === null || ! $event->whole) {
            return null;
        }
        if ($bySession) {
            return new self($event->picture, ShowPersonsEventPicture::path($event->id, $event->picture->id));
        }

        return $event->whoCanCome->audience === EventAudience::Everyone ? new self($event->picture, ShowEventPicture::path($event->id, $event->picture->id)) : null;
    }
}
