<?php

declare(strict_types=1);

namespace App\Enums\Hardware;

/**
 * Where a piece of hardware stands (docs/design.md D38, R586), worked out from its record, its keys and
 * when it was last seen whenever it is asked, and never stored. The first that fits is its state:
 * retired, not set up, revoked, offline, online.
 */
enum HardwareState: string
{
    /** It has never been set up: no key was ever made for it. A set-up code may be waiting. */
    case NotSetUp = 'notSetUp';

    /** Its key works, and it was seen within its type's pace and ten seconds. */
    case Online = 'online';

    /**
     * Its key works, and it was last seen, or its key made where it was never seen, longer ago than its
     * type's pace and ten seconds.
     */
    case Offline = 'offline';

    /** It was set up and no key of it works. Setting it up again brings it back. */
    case Revoked = 'revoked';

    /** It is gone, and is kept on record only. Nothing is done with it any more. */
    case Retired = 'retired';

    /**
     * Whether a key of it works: online or offline.
     */
    public function hasWorkingKey(): bool
    {
        return $this === self::Online || $this === self::Offline;
    }
}
