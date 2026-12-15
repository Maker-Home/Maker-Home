<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Contracts\Sessions\Teaching;

/**
 * A record reached by the people who teach the session it is, or is under (docs/design.md EVT-11, PRM-15):
 * a session, and later what belongs to one session. The record names its event; who teaches it is the events
 * part's to say ({@see Teaching}), read each time it is asked, so a person taken off a class reaches it no
 * more at once. The permission function answers the relationship `instructor` for a caller who is one of
 * them, with their roles' powers live.
 */
interface InstructedRecord
{
    /**
     * The row key of the session the record is, or is under.
     */
    public function instructedSessionKey(): int;
}
