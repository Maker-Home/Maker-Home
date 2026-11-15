<?php

declare(strict_types=1);

namespace App\Jobs\Hooks;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Hooks\WebhookSender;

/**
 * One delivery of a hook to an outgoing webhook (docs/design.md INT-8): each try is a run of this job,
 * and a failed try puts it back on the queue after the queue's next delay, so the tries grow apart; after
 * the last one the delivery is failed, which its log shows. A replay pushes it again.
 */
final class DeliverWebhook extends QueuedJob
{
    /**
     * @param  string  $deliveryId  The delivery's public id.
     */
    public function __construct(public readonly string $deliveryId) {}

    /**
     * Try it once.
     *
     * @param  WebhookSender  $sender  Sends it.
     *
     * @throws \JsonException When the stored body is not JSON.
     */
    public function handle(WebhookSender $sender): void
    {
        $next = $sender->attempt($this->deliveryId, $this->attempts());
        if ($next !== null) {
            // The moment the log records, not a count of seconds from now: the try itself takes time.
            $this->release($next);
        }
    }
}
