<?php

declare(strict_types=1);

namespace App\Enums;

use App\Contracts\PersonAuthorization;
use App\Services\Registrations\RosterAuthorization;

/**
 * The rules that give a caller a person beside the visibility classes (docs/design.md API-4, SEC-10),
 * each with the class that asks it again: the row kept for a repeat names a rule by its value.
 */
enum PersonAuthorizationType: string
{
    /** A person on a class's roster, given to its instructors (EVT-9). */
    case Roster = 'roster';

    /**
     * The class that asks the rule again.
     *
     * @return class-string<PersonAuthorization>
     */
    public function authorization(): string
    {
        return match ($this) {
            self::Roster => RosterAuthorization::class,
        };
    }
}
