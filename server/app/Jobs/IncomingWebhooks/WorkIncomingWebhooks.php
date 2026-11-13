<?php

declare(strict_types=1);

namespace App\Jobs\IncomingWebhooks;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\IncomingWebhooks\IncomingWebhookWorker;

/**
 * Works the waiting calls about one record of one provider, in the order they arrived (docs/design.md
 * OPS-13, D164). It is pushed when a call is stored and when one is replayed, and names the record, not
 * the call: the order is read from the stored rows, never from the queue, so any job for a record works
 * every call that waits for it. When another worker is working that record now, the job is put back to
 * be tried again shortly.
 */
final class WorkIncomingWebhooks extends QueuedJob
{
    /** How long it waits for another worker to finish the record, in seconds. */
    public const float LOCK_WAIT_SECONDS = 10.0;

    /** How long it waits before it is tried again, when another worker held the record past the wait. */
    public const int RETRY_DELAY_SECONDS = 5;

    /**
     * @param  string  $providerId  The provider's public id.
     * @param  string  $recordKey  The record, by the provider's own key.
     */
    public function __construct(
        public readonly string $providerId,
        public readonly string $recordKey,
    ) {}

    /**
     * Work the record's calls.
     *
     * @param  IncomingWebhookWorker  $worker  Works them.
     */
    public function handle(IncomingWebhookWorker $worker): void
    {
        if (! $worker->work($this->providerId, $this->recordKey, self::LOCK_WAIT_SECONDS)) {
            $this->release(self::RETRY_DELAY_SECONDS);
        }
    }
}
