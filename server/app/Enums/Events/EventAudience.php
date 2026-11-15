<?php

declare(strict_types=1);

namespace App\Enums\Events;

/**
 * Who an event is for (docs/design.md EVT-2, EVT-12, EVT-26): everyone, members, or nobody but the admins, for a private use of a room.
 */
enum EventAudience: string
{
    /** Anyone may see it on the calendar. */
    case Everyone = 'everyone';

    /** Members in good standing or in grace see it; anyone else sees nothing of it on a list, and is refused it by its id. */
    case Members = 'members';

    /** A private use of a room: it holds the room and only the admins see it. It is never published. */
    case Private = 'private';
}
