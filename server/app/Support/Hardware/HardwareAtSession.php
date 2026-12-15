<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Contracts\Permissions\InstructedRecord;
use App\Models\Hardware\Hardware;
use App\Models\Sessions\Session;

/**
 * A piece of hardware that may be pointed at an event, named by a path under that event (docs/design.md
 * HW-11, SEC-10): a record of the event, so who may point a tablet at a class is asked of the class, as a
 * check-in is, and never of the hardware. An instructor of the class reaches it through the relationship
 * `instructor`, and an admin by a role that gives the permission for every class; seeing hardware is not
 * asked.
 */
final readonly class HardwareAtSession implements InstructedRecord
{
    /**
     * @param  Hardware  $hardware  The piece, not retired, of a type that is pointed at a session.
     * @param  Session  $session  The session the path names.
     */
    public function __construct(
        public Hardware $hardware,
        public Session $session,
    ) {}

    /**
     * The row key of the session the path names.
     */
    #[\Override]
    public function instructedSessionKey(): int
    {
        return $this->session->id;
    }
}
