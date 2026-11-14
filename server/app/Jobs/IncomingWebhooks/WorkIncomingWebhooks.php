<?php

declare(strict_types=1);

namespace App\Jobs\IncomingWebhooks;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\IncomingWebhooks\IncomingWebhookWorker;
use Illuminate\Queue\Attributes\Timeout;

/**
 * Works the waiting calls about one record of one plugin, in the order they arrived (docs/design.md
 * OPS-13, D164). It is pushed when a call is stored, when one is replayed, when its plugin is handed
 * out again, and by itself to go on with a long record or to ask a sender back later; it names the
 * record, not the call: the order is read from the stored rows, never from the queue, so any job for a
 * record works every call that waits for it. When another worker is working that record now, a fresh job
 * is pushed for a little later, so a busy record costs no try; when this worker cannot find the plugin,
 * the job is put back to be tried again. Each job has a run of its own, which marks the calls it begins.
 *
 * Its time limit is above the worst case of the work it starts: the wait for the record's lock, the
 * time it goes on starting calls, and one call asked back and processed, each call to the plugin at its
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

    /** The run of this job, random, which marks each call it begins and names it when it fails for good. */
    public readonly string $run;

    /**
     * @param  string  $pluginId  The plugin's public id.
     * @param  string  $recordKey  The record, by the plugin's own key.
     */
    public function __construct(
        public readonly string $pluginId,
        public readonly string $recordKey,
    ) {
        $this->run = bin2hex(random_bytes(16));
    }

    /**
     * Work the record's calls.
     *
     * @param  IncomingWebhookWorker  $worker  Works them.
     */
    public function handle(IncomingWebhookWorker $worker): void
    {
        $retryAfter = $worker->work($this->pluginId, $this->recordKey, self::LOCK_WAIT_SECONDS, $this->run);
        if ($retryAfter !== null) {
            $this->release($retryAfter);
        }
    }
}
