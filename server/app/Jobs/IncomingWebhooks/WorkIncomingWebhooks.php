<?php

declare(strict_types=1);

namespace App\Jobs\IncomingWebhooks;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\IncomingWebhooks\IncomingWebhookWorker;
use Illuminate\Queue\Attributes\Timeout;

/**
 * Works the waiting calls about one record of one provider, in the order they arrived (docs/design.md
 * OPS-13, D164). It is pushed when a call is stored, when one is replayed, when its provider is handed
 * out again, and by itself to go on with a long record or to ask a sender back later; it names the
 * record, not the call: the order is read from the stored rows, never from the queue, so any job for a
 * record works every call that waits for it. When another worker is working that record now, or this
 * worker cannot find the provider, the job is put back to be tried again.
 *
 * Its time limit is above the worst case of the work it starts: the wait for the record's lock, the
 * time it goes on starting calls, and one call asked back and processed, each call to the provider at its
 * default limit. It stays below the queue's `retry_after`, so no second worker takes a job still running.
 * A job that fails for good leaves the call it was on settled ({@see IncomingWebhookWorker::giveUp()}).
 */
#[Timeout(self::TIMEOUT_SECONDS)]
final class WorkIncomingWebhooks extends QueuedJob
{
    /** How long it waits for another worker to finish the record, in seconds. */
    public const float LOCK_WAIT_SECONDS = 10.0;

    /** The most seconds one run of the job may take before the worker ends it. */
    public const int TIMEOUT_SECONDS = 85;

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
        $retryAfter = $worker->work($this->providerId, $this->recordKey, self::LOCK_WAIT_SECONDS);
        if ($retryAfter !== null) {
            $this->release($retryAfter);
        }
    }
}
