<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Hooks\WebhookDeliveryState;
use App\Services\JobQueue\QueuePayloads;
use App\Support\Hooks\WebhookSignature;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends one delivery of a hook to its subscription's address, once (docs/design.md INT-8, SEC-65): signed
 * over the time and the body with the subscription's secret, through {@see OutboundHttp}, which checks
 * where the address points at this call.
 *
 * An answer in the 200s delivers it. Anything else (another status, no answer in time, an address that
 * may not be called) is a failed try: the delivery waits again after the queue's next delay, and after
 * the queue's last try it is failed for good, where a person sees it and can replay it. A delivery whose
 * subscription was removed is failed without being sent, and one already delivered is left as it is, so
 * a try run twice sends nothing more. The log names the delivery, never the address, the body or the
 * secret.
 */
final readonly class WebhookSender
{
    /**
     * @param  WebhookDeliveries  $deliveries  The delivery log.
     * @param  WebhookSubscriptions  $subscriptions  The subscriptions and their secrets.
     * @param  OutboundHttp  $http  Calls the address.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private WebhookDeliveries $deliveries,
        private WebhookSubscriptions $subscriptions,
        private OutboundHttp $http,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Try a delivery once.
     *
     * @param  string  $deliveryId  The delivery's public id.
     * @param  int  $attempt  Which try of its job this is, from 1.
     * @return ?int The seconds to wait before the next try; null when there is none to make.
     *
     * @throws \RuntimeException When the secret does not decrypt with the keys this process holds.
     */
    public function attempt(string $deliveryId, int $attempt): ?int
    {
        $delivery = $this->deliveries->find($deliveryId);
        if ($delivery === null || $delivery->state === WebhookDeliveryState::Delivered) {
            return null;
        }
        $context = ['deliveryId' => $delivery->publicId, 'webhookSubscriptionId' => $delivery->subscriptionId, 'hook' => $delivery->hookName->value, 'attempt' => $attempt];
        $subscription = $this->subscriptions->byRowId($delivery->subscriptionRowId);
        if ($subscription === null || $subscription->removed_at !== null) {
            $this->deliveries->failUnsent($delivery);
            $this->log->info('Webhook delivery not sent: its subscription was removed', $context);

            return null;
        }
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $timestamp = $now->format(WebhookSignature::TIMESTAMP_FORMAT);
        $answer = $this->http->post($subscription->address, $delivery->body, [
            'Content-Type' => 'application/json',
            WebhookSignature::TIMESTAMP_HEADER => $timestamp,
            WebhookSignature::SIGNATURE_HEADER => WebhookSignature::sign($this->subscriptions->signingSecret($subscription), $timestamp, $delivery->body),
        ]);
        $status = $answer instanceof Refusal ? null : $answer->status;
        if (! $answer instanceof Refusal && $answer->succeeded()) {
            $this->deliveries->recordAttempt($delivery, $status, WebhookDeliveryState::Delivered, null);
            $this->log->info('Webhook delivered', [...$context, 'status' => $status]);

            return null;
        }
        $why = $answer instanceof Refusal ? $answer->code->value : ($answer->failure ?? 'status');
        if ($attempt >= QueuePayloads::TRIES) {
            $this->deliveries->recordAttempt($delivery, $status, WebhookDeliveryState::Failed, null);
            $this->log->warning('Webhook delivery failed for good', [...$context, 'status' => $status, 'reason' => $why]);

            return null;
        }
        $delay = QueuePayloads::BACKOFF_SECONDS[min($attempt, count(QueuePayloads::BACKOFF_SECONDS)) - 1];
        $this->deliveries->recordAttempt($delivery, $status, WebhookDeliveryState::Waiting, $now->addSeconds($delay)->toDateTimeImmutable());
        $this->log->warning('Webhook delivery failed, to be tried again', [...$context, 'status' => $status, 'reason' => $why, 'retryInSeconds' => $delay]);

        return $delay;
    }
}
