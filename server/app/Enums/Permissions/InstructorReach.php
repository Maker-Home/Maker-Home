<?php

declare(strict_types=1);

namespace App\Enums\Permissions;

use App\Enums\Catalogue\Permission;

/**
 * How far the relationship `instructor` reaches a class for a permission (docs/design.md EVT-11, EVT-46, INS-9):
 * the one rule of who teaches now for most; the class's time for messages for the messages about a registration;
 * and, for asking for a reimbursement, every class the person is named on, canceled or submitted, since supplies
 * bought are owed whatever became of the class.
 */
enum InstructorReach: string
{
    /** The class counts now: named on it, not canceled, and not done with (EVT-11). */
    case Teaching = 'teaching';

    /** Named on a class not canceled whose time for messages has not passed (EVT-46). */
    case Messaging = 'messaging';

    /** Named on the class, whatever became of it (INS-9). */
    case Named = 'named';

    /** The permissions of the messages about a registration. */
    private const array MESSAGING = ['events.eventRegistrationMessage.create', 'events.eventRegistrationMessage.mine.create', 'events.eventRegistrationMessage.view', 'events.eventRegistrationMessage.mine.view'];

    /** The permissions reached on every class the person is named on. */
    private const array NAMED = ['money.reimbursementRequest.mine.create'];

    /**
     * The reach of the keys asked: of the messages where any is one of theirs, the named classes where any is
     * one of those, and the one rule otherwise.
     *
     * @param  list<Permission>  $keys  The keys asked.
     */
    public static function of(array $keys): self
    {
        foreach ($keys as $key) {
            if (in_array($key->value, self::MESSAGING, true)) {
                return self::Messaging;
            }
            if (in_array($key->value, self::NAMED, true)) {
                return self::Named;
            }
        }

        return self::Teaching;
    }
}
