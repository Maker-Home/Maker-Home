<?php

declare(strict_types=1);

namespace App\Jobs\NoShows;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\NoShows\BlockedRegistrationNotices;

/**
 * Sends the email to an address refused for a block from registering (docs/design.md EVT-4, EVT-21):
 * pushed once the transaction of the refused call has ended, and run in the worker, outside any
 * transaction, as the notifier needs. The worker reads the blocks again, so an address whose block ended
 * meanwhile is told nothing. A notice whose transport cannot take it now throws, and the job is tried
 * again; the notifier sends nothing twice for one block on one day.
 */
final class SendBlockedRegistrationNotice extends QueuedJob
{
    /**
     * @param  string  $email  The address typed.
     */
    public function __construct(public readonly string $email) {}

    /**
     * Send it.
     *
     * @param  BlockedRegistrationNotices  $notices  Sends it.
     */
    public function handle(BlockedRegistrationNotices $notices): void
    {
        $notices->send($this->email);
    }
}
