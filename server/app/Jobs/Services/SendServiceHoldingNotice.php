<?php

declare(strict_types=1);

namespace App\Jobs\Services;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Services\ServiceHoldingNotices;

/**
 * Sends one of the notices of a holding of an extra service (docs/design.md MSG-2, SVC-2, SVC-6): pushed
 * in the transaction that caused it, so a change rolled back leaves no job, and run in the worker,
 * outside any transaction, as the notifier needs. A notice whose transport cannot take it now throws, and
 * the job is tried again; the notifier sends nothing twice for one cause.
 */
final class SendServiceHoldingNotice extends QueuedJob
{
    /**
     * @param  string  $notice  The notice's key, one of {@see ServiceHoldingNotices}'s.
     * @param  string  $holdingId  The public id of the holding it is about.
     */
    public function __construct(
        public readonly string $notice,
        public readonly string $holdingId,
    ) {}

    /**
     * Send it.
     *
     * @param  ServiceHoldingNotices  $notices  Sends it.
     */
    public function handle(ServiceHoldingNotices $notices): void
    {
        $notices->send($this->notice, $this->holdingId);
    }
}
