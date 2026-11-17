<?php

declare(strict_types=1);

namespace App\Jobs\ClassRequests;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\ClassRequests\ClassRequestNotices;

/**
 * Sends one of the notices of a class request to the person who asked (docs/design.md EVT-17, MSG-2):
 * pushed in the transaction that ended the request, so a change rolled back leaves no job, and run in the
 * worker, outside any transaction, as the notifier needs.
 */
final class SendClassRequestNotice extends QueuedJob
{
    /**
     * @param  string  $notice  The notice's key, one of {@see ClassRequestNotices}'s sent to a person.
     * @param  string  $requestId  The public id of the request it is about.
     */
    public function __construct(
        public readonly string $notice,
        public readonly string $requestId,
    ) {}

    /**
     * Send it.
     *
     * @param  ClassRequestNotices  $notices  Sends it.
     */
    public function handle(ClassRequestNotices $notices): void
    {
        $notices->send($this->notice, $this->requestId);
    }
}
