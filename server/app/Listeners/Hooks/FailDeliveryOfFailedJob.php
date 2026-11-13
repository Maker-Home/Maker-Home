<?php

declare(strict_types=1);

namespace App\Listeners\Hooks;

use App\Jobs\Hooks\DeliverWebhook;
use App\Services\Hooks\WebhookDeliveries;
use Illuminate\Queue\Events\JobFailed;

/**
 * Fails a delivery whose job failed for good without recording its last try (docs/design.md INT-8,
 * ADM-5): the job threw past its last try, or its worker was ended and the queue gave up on it. The
 * delivery is then failed, where a person sees it and can replay it, and never stays waiting with no job
 * to send it. Every other job that fails is left to the queue.
 */
final readonly class FailDeliveryOfFailedJob
{
    /**
     * @param  WebhookDeliveries  $deliveries  The delivery log.
     */
    public function __construct(private WebhookDeliveries $deliveries) {}

    /**
     * A job has failed for good.
     *
     * @param  JobFailed  $event  Laravel's event.
     */
    public function handle(JobFailed $event): void
    {
        if ($event->job->resolveName() !== DeliverWebhook::class) {
            return;
        }
        $command = $event->job->payload()['data']['command'] ?? null;
        $job = is_string($command) ? unserialize($command, ['allowed_classes' => [DeliverWebhook::class]]) : null;
        if ($job instanceof DeliverWebhook) {
            $this->deliveries->failAfterError($job->deliveryId);
        }
    }
}
