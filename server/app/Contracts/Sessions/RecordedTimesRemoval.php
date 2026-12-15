<?php

declare(strict_types=1);

namespace App\Contracts\Sessions;

/**
 * What goes when an event is given another start (docs/design.md INS-2), as the time entries part answers it
 * to the events part: the times each instructor started and stopped the class are removed first, in the same
 * transaction and through the audit path, so no start pressed for the old time counts toward the new one, and
 * the trail shows what was there. A session whose start stays, its end moved or not, keeps them.
 */
interface RecordedTimesRemoval
{
    /**
     * Remove what is recorded of a class about to be given another start.
     *
     * @param  int  $sessionKey  The session's row key.
     */
    public function deleteForSession(int $sessionKey): void;
}
