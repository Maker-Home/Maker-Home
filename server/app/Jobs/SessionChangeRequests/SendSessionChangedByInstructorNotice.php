<?php

declare(strict_types=1);

namespace App\Jobs\SessionChangeRequests;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\SessionChangeRequests\SessionChangedByInstructorNotice;

/**
 * Tells the events role of a class its instructor moved or canceled themselves, while nobody was signed up
 * for it (docs/design.md EVT-11, NTF-5): pushed in the transaction that made the change, so a change rolled
 * back leaves no job, and run in the worker, outside any transaction, as the notifier needs.
 */
final class SendSessionChangedByInstructorNotice extends QueuedJob
{
    /**
     * @param  string  $requestId  The public id of the request the change was made at once for.
     */
    public function __construct(
        public readonly string $requestId,
    ) {}

    /**
     * Send it.
     *
     * @param  SessionChangedByInstructorNotice  $notice  Sends it.
     */
    public function handle(SessionChangedByInstructorNotice $notice): void
    {
        $notice->send($this->requestId);
    }
}
