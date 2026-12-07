<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Resources\Hooks\WebhookDelivery;
use App\Jobs\Hooks\DeliverWebhook;
use App\Services\Hooks\WebhookDeliveries;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Api\StandardRefusals;
use App\Support\Hooks\HookQueue;
use App\Support\Hooks\WebhookDeliveryRecord;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Send an outgoing webhook delivery again (docs/design.md INT-8, ADM-5): the same body, with the same
 * hook id, is put on the job queue for the same address, with the job queue's tries again.
 *
 * A delivery that is waiting already is answered as it stands and its job is not pushed again, also when
 * two replays come at once, so a replay sends nothing twice. The answer leaves out what was sent, as a
 * list does: the body is read only by reading one delivery, behind its own permission and a recent
 * reauthentication. A delivery on a subscription that was removed is answered as not found: nothing more is
 * delivered to that address.
 */
final readonly class ReplayWebhookDelivery
{
    /**
     * @param  WebhookDeliveries  $deliveries  The delivery log.
     * @param  WebhookSubscriptions  $subscriptions  Whether its subscription holds.
     * @param  Dispatcher  $bus  Pushes the delivery's job.
     * @param  HookQueue  $queue  The queue it goes on.
     */
    public function __construct(
        private WebhookDeliveries $deliveries,
        private WebhookSubscriptions $subscriptions,
        private Dispatcher $bus,
        private HookQueue $queue,
    ) {}

    /**
     * Send it again.
     *
     * @param  WebhookDeliveryRecord  $webhookDeliveryId  The delivery the path named.
     * @return WebhookDelivery|Refusal A refusal with code `notFound` for a delivery on a removed subscription.
     *
     * @throws \LogicException When the delivery is gone, which a waiting one never is.
     */
    public function __invoke(WebhookDeliveryRecord $webhookDeliveryId): WebhookDelivery|Refusal
    {
        $subscription = $this->subscriptions->byRowId($webhookDeliveryId->subscriptionRowId);
        if ($subscription === null || $subscription->removed_at !== null) {
            return StandardRefusals::notFound();
        }
        if ($this->deliveries->replay($webhookDeliveryId)) {
            $this->bus->dispatch((new DeliverWebhook($webhookDeliveryId->publicId))->onQueue($this->queue->deliveries));
        }
        $now = $this->deliveries->find($webhookDeliveryId->publicId) ?? throw new \LogicException('A delivery is never purged while it waits.');

        return WebhookDelivery::inList($now);
    }
}
