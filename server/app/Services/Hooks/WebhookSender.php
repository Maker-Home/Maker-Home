<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Hooks\WebhookDeliveryState;
use App\Http\Resources\Hooks\HookDelivery;
use App\Listeners\Hooks\FailDeliveryOfFailedJob;
use App\Services\Audit\AuditPath;
use App\Services\JobQueue\QueuePayloads;
use App\Support\Hooks\OutboundAnswer;
use App\Support\Hooks\WebhookSignature;
use App\Support\Refusal;
use App\Support\System\AlertHandler;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends one delivery of a hook to its subscription's address, once (docs/design.md INT-8, SEC-65): signed
 * over the time and the body with the subscription's secret, through {@see OutboundHttp}, which checks
 * where the address points at this call.
 *
 * An answer in the 200s delivers it. Anything else (another status, no answer in time, an address that
 * may not be called, a secret that does not decrypt) is a failed try: the delivery waits again after the queue's next delay, and after
 * the queue's last try it is failed for good, where a person sees it and can replay it. A delivery whose
 * subscription was removed is failed without being sent, and one already delivered is left as it is, so
 * a try run twice sends nothing more. A delivery whose kept body no longer reads as a hook's body
 * ({@see HookDelivery::readBody()}) is never sent: it is failed for good with one line at error, and a
 * replay of it fails the same way. Whether the hook's facts go is read from the subscription at each
 * try, so one no longer marked as carrying personal data is sent none, whatever was kept at fan-out
 * (INT-8). A delivery taken by a subscription that carries personal data is an export, and is recorded
 * on the audit path as one in the transaction that records it delivered: the subscription, the hook, the
 * delivery, how many people it named and the address it went to (AUD-2, REP-7), so the delivery log can
 * be purged and the record that the data left stays. A try whose job fails for good without recording itself is failed by
 * {@see FailDeliveryOfFailedJob}. The log names the delivery, never the address, the body or the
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
     * @param  ConnectionResolverInterface  $connections  The transaction a delivery and its export are recorded in. Its default connection is asked at each call.
     * @param  AuditPath  $audit  Records the export.
     */
    public function __construct(
        private WebhookDeliveries $deliveries,
        private WebhookSubscriptions $subscriptions,
        private OutboundHttp $http,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private ConnectionResolverInterface $connections,
        private AuditPath $audit,
    ) {}

    /**
     * Try a delivery once.
     *
     * @param  string  $deliveryId  The delivery's public id.
     * @param  int  $attempt  Which try of its job this is, from 1.
     * @return ?\DateTimeImmutable When the next try is made, as the log records it, so the job waits for
     *                             that same moment; null when there is none to make.
     *
     * @throws \JsonException When the stored body is not JSON.
     */
    public function attempt(string $deliveryId, int $attempt): ?\DateTimeImmutable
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
        $sent = HookDelivery::readBody($delivery->body);
        if ($sent === null) {
            // Kept in a form the code no longer reads, as a body from before its hook was renamed is: posted, it
            // could never be recorded as taken, and would be posted again on every try with whatever it carries.
            $this->deliveries->failUnsent($delivery);
            $this->log->error('Webhook delivery not sent: what was kept of it no longer reads', [...$context, AlertHandler::ABOUT => 'webhook subscription '.$delivery->subscriptionId]);

            return null;
        }
        if (! $subscription->carries_personal_data) {
            $delivery = $this->deliveries->withoutFacts($delivery);
        }
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $timestamp = $now->format(WebhookSignature::TIMESTAMP_FORMAT);
        try {
            $answer = $this->http->post($subscription->address, $delivery->body, [
                'Content-Type' => 'application/json',
                WebhookSignature::TIMESTAMP_HEADER => $timestamp,
                WebhookSignature::SIGNATURE_HEADER => WebhookSignature::sign($this->subscriptions->signingSecret($subscription), $timestamp, $delivery->body),
            ]);
        } catch (\RuntimeException $failure) {
            // A secret that does not decrypt, or a call that failed in a way nobody foresaw: a failed try
            // like any other, so the delivery still reaches its failed state and can be replayed.
            $this->log->error('Webhook delivery could not be sent', [...$context, 'exception' => $failure::class, AlertHandler::ABOUT => 'webhook subscription '.$delivery->subscriptionId]);
            $answer = new OutboundAnswer(null, 'error');
        }
        $status = $answer instanceof Refusal ? null : $answer->status;
        if (! $answer instanceof Refusal && $answer->succeeded()) {
            $this->connections->connection()->transaction(function () use ($delivery, $status, $subscription, $sent): void {
                $this->deliveries->recordAttempt($delivery, $status, WebhookDeliveryState::Delivered, null);
                if ($subscription->carries_personal_data) {
                    $this->audit->recordExport($subscription, self::peopleIn($sent), $subscription->address, [
                        'hook' => $delivery->hookName->value,
                        'webhookDeliveryId' => $delivery->publicId,
                    ]);
                }
            });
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
        $next = $now->addSeconds($delay)->toDateTimeImmutable();
        $this->deliveries->recordAttempt($delivery, $status, WebhookDeliveryState::Waiting, $next);
        $this->log->warning('Webhook delivery failed, to be tried again', [...$context, 'status' => $status, 'reason' => $why, 'retryInSeconds' => $delay]);

        return $next;
    }

    /**
     * How many people a delivery names: the distinct ids it gives under `personId` or a name ending in
     * `PersonId`.
     *
     * @param  HookDelivery  $sent  The delivery as it was sent.
     */
    private static function peopleIn(HookDelivery $sent): int
    {
        $people = [];
        foreach ($sent->ids as $name => $id) {
            if ($name === 'personId' || str_ends_with($name, 'PersonId')) {
                $people[$id->value] = true;
            }
        }

        return count($people);
    }
}
