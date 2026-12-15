<?php

declare(strict_types=1);

namespace App\Jobs\Registrations;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Registrations\SessionPassNotices;

/**
 * Issues and sends a new session pass in place of a lost one (docs/design.md EVT-33, R57, R42), pushed in the
 * transaction of the call that asks for it, so a call rolled back sends nothing, and run in the worker,
 * outside any transaction, as the notifier needs. Its payload names the registration, the last pass the new
 * one replaces and the asking: the pass is made in the worker, so its text is never in the queue. A notice
 * whose transport cannot take it now throws, and the job is tried again; the notifier sends nothing twice
 * for one asking.
 */
final class SendNewSessionPass extends QueuedJob
{
    /**
     * @param  string  $registrationId  The public id of the registration.
     * @param  int  $replacesUpTo  The row key of the last pass issued when the new one was asked for.
     * @param  string  $order  The public id of the asking.
     */
    public function __construct(
        public readonly string $registrationId,
        public readonly int $replacesUpTo,
        public readonly string $order,
    ) {}

    /**
     * Send it.
     *
     * @param  SessionPassNotices  $notices  Issues and sends it.
     */
    public function handle(SessionPassNotices $notices): void
    {
        $notices->send($this->registrationId, $this->replacesUpTo, $this->order);
    }
}
