<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How an event's seats stand, as a line of the calendar marks them: plain while there are many, amber
 * for the last few, red when full, and grey for an event that needs no sign-up. The words beside the
 * mark (how many are left) come with the event.
 */
enum CalendarSeats: string
{
    case Plenty = 'plenty';
    case Few = 'few';
    case Full = 'full';
    case NoSignUp = 'noSignUp';

    /**
     * The class of the mark.
     */
    public function classes(): string
    {
        return match ($this) {
            self::Plenty => 'mh-seats',
            self::Few => 'mh-seats mh-seats--few',
            self::Full => 'mh-seats mh-seats--full',
            self::NoSignUp => 'mh-seats mh-seats--none',
        };
    }
}
