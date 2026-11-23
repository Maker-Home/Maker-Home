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

    /** Seen only by the roles that see what admins record for their own work; never shown in the website directory. */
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
     * Whether a value of this class is seen by someone a value of the other class is not: a name's value
     * is seen wherever the name is, a profile's by the person and their guardian too, and an admin's only
     * by the roles that see what admins record. So a change from the other to this would open values
     * already written to readers the people who wrote them never chose.
     *
     * @param  self  $other  The class it would change from.
     */
    public function isWiderThan(self $other): bool
    {
        return $this->breadth() > $other->breadth();
    }

    /**
     * How widely a value of this class is seen, from the narrowest up.
     */
    private function breadth(): int
    {
        return match ($this) {
            self::Admin => 0,
            self::Profile => 1,
            self::Name => 2,
        };
    }

    /**
     * Whether a member may choose to show a value of a field of this class in the website directory: a value
     * admins keep for their own work is never shown there.
     */
    public function mayBeShownInWebsiteDirectory(): bool
    {
        return $this !== self::Admin;
    }
}
