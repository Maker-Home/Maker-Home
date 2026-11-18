<?php

declare(strict_types=1);

namespace App\Jobs\EventChangeRequests;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\EventChangeRequests\EventChangeRequestNotices;

/**
 * Sends one of the notices of a request to move or cancel a class to the instructor who asked
 * (docs/design.md EVT-11, MSG-2): pushed in the transaction that decided the request, so a decision rolled
 * back leaves no job, and run in the worker, outside any transaction, as the notifier needs.
 */
final class SendEventChangeRequestNotice extends QueuedJob
{
    /**
     * @param  string  $notice  The notice's key, one of {@see EventChangeRequestNotices}'s.
     * @param  string  $requestId  The public id of the request it is about.
     */
    public function __construct(
        public readonly string $notice,
        public readonly string $requestId,
    ) {}

    /**
     * Send it.
     *
     * @param  EventChangeRequestNotices  $notices  Sends it.
     */
    public function handle(EventChangeRequestNotices $notices): void
    {
        $notices->send($this->notice, $this->requestId);
    }
}
