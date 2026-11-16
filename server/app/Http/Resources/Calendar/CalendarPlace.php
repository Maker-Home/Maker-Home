<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Events\EventPlaceType;

/**
 * Where an event is, as the API gives it (docs/design.md EVT-29): a room, by its id and name, online, or a
 * place elsewhere in one line of words, which a client shows as plain text. An online event's link is
 * never here: admins read it on the managed event alone.
 */
final readonly class CalendarPlace
{
    /**
     * @param  EventPlaceType  $type  Which of the three.
     * @param  ?CalendarNamed  $room  The room, for a room; null otherwise.
     * @param  ?string  $words  The words, for a place elsewhere; null otherwise.
     */
    public function __construct(
        public EventPlaceType $type,
        public ?CalendarNamed $room,
        public ?string $words,
    ) {}
}
