<?php

declare(strict_types=1);

namespace App\Enums\Permissions;

use App\Enums\Catalogue\Permission;

/**
 * How far the relationship `instructor` reaches a session for a permission (docs/design.md EVT-11, EVT-46): the one
 * rule of who teaches now for most, and the session's time for messages for the messages about a registration.
 */
enum InstructorAuthorization: string
{
    /** The session counts now: named on it, not canceled, and not done with (EVT-11). */
    case Teaching = 'teaching';

    /** Named on a session not canceled whose time for messages has not passed (EVT-46). */
    case Messaging = 'messaging';

    /** The permissions of the messages about a registration. */
    private const array MESSAGING = ['events.registrationMessage.create', 'events.registrationMessage.mine.create', 'events.registrationMessage.view', 'events.registrationMessage.mine.view'];

    /**
     * The reach of the keys asked: of the messages where any is one of theirs, and the one rule otherwise.
     *
     * @param  list<Permission>  $keys  The keys asked.
     */
    public static function of(array $keys): self
    {
        foreach ($keys as $key) {
            if (in_array($key->value, self::MESSAGING, true)) {
                return self::Messaging;
            }
        }

        return self::Teaching;
    }
}
