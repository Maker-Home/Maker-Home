<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * Why the system cancels a later registration whose prerequisite session was not passed (docs/design.md
 * CERT-5).
 */
enum PrerequisiteCancelReason: string
{
    /** The window passed with no other session of the granting program registered for. */
    case WindowPassed = 'windowPassed';

    /** No session that gives it in time is open for registration. */
    case NoClass = 'noClass';

    /** The later session starts within the window, so there is no time for another session. */
    case TooSoon = 'tooSoon';

    /**
     * Why, in a sentence for the person.
     *
     * @param  string  $program  The granting program's name.
     * @param  string  $sessionTitle  The later class's title.
     */
    public function words(string $program, string $sessionTitle): string
    {
        return match ($this) {
            self::WindowPassed => "No other class of {$program} was registered for in time.",
            self::NoClass => "No other class of {$program} that ends before {$sessionTitle} starts is open for registration.",
            self::TooSoon => "{$sessionTitle} starts too soon to take another class of {$program} first.",
        };
    }
}
