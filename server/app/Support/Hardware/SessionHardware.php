<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Contracts\Permissions\InstructedRecord;
use App\Models\Sessions\Session;

/**
 * The hardware that may be pointed at an event, as a whole, as the event's list of it names it
 * (docs/design.md HW-11): a record of the event, so who may list it is asked of the class, as pointing one
 * piece is ({@see HardwareAtSession}). An instructor of the class reaches it through the relationship
 * `instructor`, and an admin by a role that gives the permission for every class; the key of hardware
 * pointed at the class does not, since it is not one of the records such a key reaches.
 */
final readonly class SessionHardware implements InstructedRecord
{
    /**
     * @param  Session  $session  The session the path names.
     */
    public function __construct(public Session $session) {}

    /**
     * The row key of the session the path names.
     */
    #[\Override]
    public function instructedSessionKey(): int
    {
        return $this->session->id;
    }
}
