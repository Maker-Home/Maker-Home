<?php

declare(strict_types=1);

namespace App\Enums\Announcements;

/**
 * Where an announcement stands at one persistent place it was posted to (docs/design.md MSG-12): worked out
 * at each read from its status, the holding of the place and what the place should hold, and never kept.
 */
enum PersistentPlaceState: string
{
    /** Not shown there yet: its start is to come, there is no room, its plugin cannot keep it now, or the next run puts it up. */
    case Waiting = 'waiting';

    /** The place shows it, whole or cut to the room there is. */
    case Shown = 'shown';

    /** It has ended, so its part is gone from the place, or was never put up. */
    case TakenDown = 'takenDown';

    /** The plugin refused the place for good: nothing more is written there until every announcement there has ended. */
    case Failed = 'failed';
}
