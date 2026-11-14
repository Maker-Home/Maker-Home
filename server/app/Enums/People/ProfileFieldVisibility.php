<?php

declare(strict_types=1);

namespace App\Enums\People;

use App\Enums\Catalogue\VisibilityClass;

/**
 * Who sees a person's value of a field the organization defines (docs/design.md MEM-13, SEC-10): one of
 * three of the catalogue's visibility classes, so a value is seen by exactly those who see that class of
 * the person's fields. No other class is offered: the others hold what the system itself records.
 */
enum ProfileFieldVisibility: string
{
    /** Seen wherever the person's name is seen, as pronouns are. */
    case Name = 'name';

    /** Seen as the person's contact details are: by the person, a guardian, and the roles that see contact details. */
    case Profile = 'profile';

    /** Seen only by the roles that see what admins record for their own work; never shown in the directory. */
    case Admin = 'admin';

    /**
     * The catalogue's visibility class the value is seen in.
     */
    public function visibilityClass(): VisibilityClass
    {
        return match ($this) {
            self::Name => VisibilityClass::Name,
            self::Profile => VisibilityClass::Profile,
            self::Admin => VisibilityClass::Admin,
        };
    }

    /**
     * Whether a member may choose to show a value of a field of this class in the directory: a value
     * admins keep for their own work is never shown there.
     */
    public function mayBeShownInDirectory(): bool
    {
        return $this !== self::Admin;
    }
}
