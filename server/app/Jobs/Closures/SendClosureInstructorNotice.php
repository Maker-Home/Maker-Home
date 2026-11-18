<?php

declare(strict_types=1);

namespace App\Jobs\Closures;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Closures\ClosureNotices;

/**
 * Tells the instructors of one event the board asked to decide about a closure (docs/design.md EVT-27,
 * D107): pushed in the transaction that declared the closure, so a declaration rolled back leaves no job,
 * and run in the worker, outside any transaction, as the notifier needs. A job run twice tells nobody
 * twice.
 */
final class SendClosureInstructorNotice extends QueuedJob
{
    /**
     * @param  string  $closureId  The public id of the closure.
     * @param  string  $eventId  The public id of the event asked.
     */
    public function __construct(
        public readonly string $closureId,
        public readonly string $eventId,
    ) {}

    /**
     * Send it.
     *
     * @param  ClosureNotices  $notices  Sends it.
     */
    public function handle(ClosureNotices $notices): void
    {
        $notices->tellInstructors($this->closureId, $this->eventId);
    }
}
