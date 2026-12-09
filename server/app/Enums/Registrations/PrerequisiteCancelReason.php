<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * Why the system cancels a later registration whose prerequisite class was not passed (docs/design.md
 * CERT-5).
 */
enum PrerequisiteCancelReason: string
{
    /** The window passed with no other class of the granting course registered for. */
    case WindowPassed = 'windowPassed';

    /** No class that gives it in time is open for registration. */
    case NoClass = 'noClass';

    /** The later class starts within the window, so there is no time for another class. */
    case TooSoon = 'tooSoon';

    /**
     * Why, in a sentence for the person.
     *
     * @param  string  $course  The granting course's name.
     * @param  string  $event  The later class's title.
     */
    public function words(string $course, string $event): string
    {
        return match ($this) {
            self::WindowPassed => "No other class of {$course} was registered for in time.",
            self::NoClass => "No other class of {$course} that ends before {$event} starts is open for registration.",
            self::TooSoon => "{$event} starts too soon to take another class of {$course} first.",
        };
    }
}
