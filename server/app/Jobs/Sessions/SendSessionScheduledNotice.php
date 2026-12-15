<?php

declare(strict_types=1);

namespace App\Jobs\Sessions;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Sessions\SessionScheduledNotice;

/**
 * Tells the events role of a class an instructor scheduled (docs/design.md EVT-11, NTF-5): pushed in the
 * transaction that scheduled it, so a class rolled back leaves no job, and run in the worker, outside any
 * transaction, as the notifier needs.
 */
final class SendSessionScheduledNotice extends QueuedJob
{
    /**
     * @param  string  $sessionId  The session's public id.
     * @param  string  $instructorId  The public id of the instructor who scheduled it.
     */
    public function __construct(
        public readonly string $sessionId,
        public readonly string $instructorId,
    ) {}

    /**
     * Send it.
     *
     * @param  SessionScheduledNotice  $notice  Sends it.
     */
    public function handle(SessionScheduledNotice $notice): void
    {
        $notice->send($this->sessionId, $this->instructorId);
    }
}
