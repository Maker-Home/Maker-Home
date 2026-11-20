<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Models\Events\Event;
use App\Support\PublicId;

/**
 * The event a piece of hardware reaches now (docs/design.md HW-11, HW-7): a check-in tablet pointed at a
 * class whose window has not closed, named by the event's id and its title. Worked out at each read, so a
 * tablet learns at its next call that it is idle once the class's window ends.
 */
final readonly class HardwarePointedAt
{
    /**
     * @param  PublicId  $eventId  The event's id.
     * @param  string  $title  The event's title, which the tablet shows.
     */
    public function __construct(
        public PublicId $eventId,
        public string $title,
    ) {}

    /**
     * The answer for the event a piece reaches; null for none.
     *
     * @param  ?Event  $event  The event; null where it reaches none.
     * @param  string  $title  Its title as people read it, a class's course's name where the class follows its course.
     */
    public static function of(?Event $event, string $title): ?self
    {
        return $event === null ? null : new self($event->publicId(), $title);
    }
}
