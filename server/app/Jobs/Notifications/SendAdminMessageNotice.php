<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Notifications\AdminMessageNotices;

/**
 * Sends the notice of a message an admin wrote to a person (docs/design.md ADM-2, MSG-8): pushed in the
 * transaction that wrote it, so a message rolled back leaves no job, and run in the worker, outside any
 * transaction, as the notifier needs. A notice whose transport cannot take it now throws, and the job is tried
 * again; the notifier sends nothing twice for one message.
 */
final class SendAdminMessageNotice extends QueuedJob
{
    /**
     * @param  string  $messageId  The public id of the message.
     */
    public function __construct(
        public readonly string $messageId,
    ) {}

    /**
     * Send it.
     *
     * @param  AdminMessageNotices  $notices  Sends it.
     */
    public function handle(AdminMessageNotices $notices): void
    {
        $notices->send($this->messageId);
    }
}
