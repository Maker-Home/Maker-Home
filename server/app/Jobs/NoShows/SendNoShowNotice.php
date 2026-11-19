<?php

declare(strict_types=1);

namespace App\Jobs\NoShows;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\NoShows\NoShowNotices;

/**
 * Sends the notice of a no-show that counts (docs/design.md EVT-21, MSG-2): pushed in the transaction that
 * found it, so a change rolled back leaves no job, and run in the worker, outside any transaction, as the
 * notifier needs. A notice whose transport cannot take it now throws, and the job is tried again; the
 * notifier sends nothing twice for one registration.
 */
final class SendNoShowNotice extends QueuedJob
{
    /**
     * @param  string  $registrationId  The public id of the registration that is a no-show.
     */
    public function __construct(public readonly string $registrationId) {}

    /**
     * Send it.
     *
     * @param  NoShowNotices  $notices  Sends it.
     */
    public function handle(NoShowNotices $notices): void
    {
        $notices->send($this->registrationId);
    }
}
