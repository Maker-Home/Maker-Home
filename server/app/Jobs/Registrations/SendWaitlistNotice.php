<?php

declare(strict_types=1);

namespace App\Jobs\Registrations;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Registrations\WaitlistNotices;

/**
 * Sends one of the notices of a place on a session's waitlist (docs/design.md EVT-31, MSG-2): pushed in the
 * transaction that caused it, so a change rolled back leaves no job, and run in the worker, outside any
 * transaction, as the notifier needs. Its link is made there, in the worker, and nowhere else.
 */
final class SendWaitlistNotice extends QueuedJob
{
    /**
     * @param  string  $notice  The notice's key, one of {@see WaitlistNotices}'s.
     * @param  string  $entryId  The public id of the place it is about.
     * @param  ?string  $cause  The moment the offer it is about runs out, so each offer is told once; null for the joining.
     */
    public function __construct(
        public readonly string $notice,
        public readonly string $entryId,
        public readonly ?string $cause = null,
    ) {}

    /**
     * Send it.
     *
     * @param  WaitlistNotices  $notices  Sends it.
     */
    public function handle(WaitlistNotices $notices): void
    {
        $notices->send($this->notice, $this->entryId, $this->cause);
    }
}
