<?php

declare(strict_types=1);

namespace App\Jobs\Events;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Events\EventMessageNotices;
use App\Support\Events\EventMessageTold;

/**
 * Sends the notices of Message the class (docs/design.md EVT-11): pushed in the transaction that took the
 * message, so a message rolled back leaves no job, and run in the worker, outside any transaction, as the
 * notifier needs. A notice whose transport cannot take it now throws, and the job is tried again; the notifier
 * sends nothing twice for one origin and one person.
 */
final class SendEventMessageNotices extends QueuedJob
{
    /**
     * @param  string  $eventId  The event's public id.
     * @param  ?string  $writerId  The public id of the person who wrote it; null for an integration key.
     * @param  string  $subject  Its subject.
     * @param  string  $body  Its message.
     * @param  list<EventMessageTold>  $told  Who each registration tells.
     */
    public function __construct(
        public readonly string $eventId,
        public readonly ?string $writerId,
        public readonly string $subject,
        public readonly string $body,
        public readonly array $told,
    ) {}

    /**
     * Send them.
     *
     * @param  EventMessageNotices  $notices  Sends them.
     */
    public function handle(EventMessageNotices $notices): void
    {
        $notices->send($this->eventId, $this->writerId, $this->subject, $this->body, $this->told);
    }
}
