<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * One word of the calendar's filter, as a chip above the list sets it in the address (`?show=classes,free`).
 * A chip is a link that adds or drops its word, so the calendar is filtered with no form and no script.
 * Each word is passed to the server as a filter of listSessions (App\Services\Calendar\CalendarFeed), and
 * the frontend filters nothing itself. The organization's own categories are chips too, but they are data
 * and not words of this list: the address names one by its id (`?category=`). The cases stand in the order
 * the chips are drawn, Mine last, and the categories come after them all, the most used first.
 */
enum CalendarShow: string
{
    /** Classes, which the server answers as the type `class`. */
    case Classes = 'classes';

    /** What a person can simply come to: the server's sessions that nobody registers for. */
    case NoSignUp = 'noSignUp';

    /** Events the server answers as free. */
    case Free = 'free';

    /**
     * The sessions the signed-in person is registered for, which the server answers as `mine`. Its chip is
     * drawn for a person signed in alone, and a visitor's address that names it is read without it.
     */
    case Mine = 'mine';

    /**
     * What the chip says.
     */
    public function label(): string
    {
        return match ($this) {
            self::Classes => 'Classes',
            self::NoSignUp => 'No sign-up needed',
            self::Free => 'Free',
            self::Mine => 'Mine',
        };
    }
}
