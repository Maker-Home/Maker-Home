<?php

declare(strict_types=1);

namespace App\Jobs\Services;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Services\ServiceWaitlistNotices;

/**
 * Sends one of the notices of an entry on the waitlist of an extra service (docs/design.md SVC-10, MSG-2):
 * pushed in the transaction that caused it, so a change rolled back leaves no job, and run in the worker,
 * outside any transaction, as the notifier needs.
 */
final class SendServiceWaitlistNotice extends QueuedJob
{
    /**
     * @param  string  $notice  The notice's key, one of {@see ServiceWaitlistNotices}'s.
     * @param  string  $entryId  The public id of the entry it is about.
     * @param  string  $cause  The moment the offer it is about runs out, so each offer is told once.
     */
    public function __construct(
        public readonly string $notice,
        public readonly string $entryId,
        public readonly string $cause,
    ) {}

    /**
     * Send it.
     *
     * @param  ServiceWaitlistNotices  $notices  Sends it.
     */
    public function handle(ServiceWaitlistNotices $notices): void
    {
        $notices->send($this->notice, $this->entryId, $this->cause);
    }
}
