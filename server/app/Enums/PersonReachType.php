<?php

declare(strict_types=1);

namespace App\Enums;

use App\Contracts\PersonReach;
use App\Services\Registrations\RosterReach;

/**
 * The rules that give a caller a person beside the visibility classes (docs/design.md API-4, SEC-10),
 * each with the class that asks it again: the row kept for a repeat names a rule by its value.
 */
enum PersonReachType: string
{
    /** A person on a class's roster, given to its instructors and to whoever sees their name (EVT-9, R129). */
    case Roster = 'roster';

    /**
     * The class that asks the rule again.
     *
     * @return class-string<PersonReach>
     */
    public function reach(): string
    {
        return match ($this) {
            self::Roster => RosterReach::class,
        };
    }
}
