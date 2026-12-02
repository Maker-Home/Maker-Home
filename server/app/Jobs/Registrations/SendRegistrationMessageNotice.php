<?php

declare(strict_types=1);

namespace App\Jobs\Registrations;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Registrations\RegistrationMessageNotices;

/**
 * Sends the notices of a message about a registration (docs/design.md EVT-46): pushed in the transaction that
 * wrote it, so a message rolled back leaves no job, and run in the worker, outside any transaction, as the
 * notifier needs. A notice whose transport cannot take it now throws, and the job is tried again; the notifier
 * sends nothing twice for one message.
 */
final class SendRegistrationMessageNotice extends QueuedJob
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
     * @param  RegistrationMessageNotices  $notices  Sends them.
     */
    public function handle(RegistrationMessageNotices $notices): void
    {
        $notices->send($this->messageId);
    }
}
