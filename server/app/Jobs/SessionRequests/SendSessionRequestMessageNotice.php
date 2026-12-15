<?php

declare(strict_types=1);

namespace App\Jobs\SessionRequests;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\SessionRequests\SessionRequestMessageNotices;

/**
 * Sends the notices of a message about a class suggestion (docs/design.md EVT-17, EVT-46): pushed in the
 * transaction that wrote it, so a message rolled back leaves no job, and run in the worker, outside any
 * transaction, as the notifier needs. The notifier sends nothing twice for one message.
 */
final class SendSessionRequestMessageNotice extends QueuedJob
{
    /**
     * @param  string  $messageId  The public id of the message.
     */
    public function __construct(
        public readonly string $messageId,
    ) {}

    /**
     * Send them.
     *
     * @param  SessionRequestMessageNotices  $notices  Sends them.
     */
    public function handle(SessionRequestMessageNotices $notices): void
    {
        $notices->send($this->messageId);
    }
}
