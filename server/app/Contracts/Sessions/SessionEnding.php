<?php

declare(strict_types=1);

namespace App\Contracts\Sessions;

use App\Models\Sessions\Session;
use App\Support\Sessions\SessionEndings;

/**
 * What goes with a session's attendance being submitted (docs/design.md INS-2, INS-3, POR-12), as the parts
 * that keep something of it answer it to the registrations part, each registered with {@see SessionEndings}
 * and none knowing another. Submitting the attendance ends the class: for a class that is timed the class
 * times record the moment of the submission as the stop of each instructor who started the class and has
 * no stop, where its times can still be taken at that moment; and the instructor pay part
 * keeps the pay arrangement and the shares in force. Each runs inside the submission's own transaction, with
 * the session's row locked, so a submission that is refused records nothing.
 */
interface SessionEnding
{
    /**
     * Record what ends with the class, as its attendance is submitted.
     *
     * @param  Session  $session  The class, its row locked by the submission.
     * @param  \DateTimeImmutable  $at  The moment of the submission.
     */
    public function recordEnding(Session $session, \DateTimeImmutable $at): void;
}
