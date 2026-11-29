<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Contracts\Hooks\BuildingHttp;
use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Hardware\HardwareState;
use App\Enums\Hooks\WebhookDeliveryState;
use App\Http\Resources\Hooks\HookDelivery;
use App\Listeners\Hooks\FailDeliveryOfFailedJob;
use App\Models\Hardware\Hardware;
use App\Services\Audit\AuditPath;
use App\Services\Hardware\HardwareService;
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
 *
 * A piece of hardware's own subscription (HW-7, INT-8) is called through {@see BuildingHttp}, plain HTTP
 * inside the building, and has three settings of its own, since a piece switched off is no fault of the
 * system and its own heartbeat brings what it missed: it is tried twice at most, at once and ten seconds
 * later; a try is failed unsent where the subscription has no address yet or the piece is not online then;
 * and its failure is no item of the system faults queue. Each line of a try that was sent gives
 * `waitedMs`, how long after the hook happened the try was made.
 */
final readonly class WebhookSender
{
    /** The most tries of a delivery to a piece of hardware: at once, and once more after the queue's first delay. */
    public const int HARDWARE_TRIES = 2;

    /**
     * @param  WebhookDeliveries  $deliveries  The delivery log.
     * @param  WebhookSubscriptions  $subscriptions  The subscriptions and their secrets.
     * @param  OutboundHttp  $http  Calls the address.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  ConnectionResolverInterface  $connections  The transaction a delivery and its export are recorded in. Its default connection is asked at each call.
     * @param  AuditPath  $audit  Records the export.
     * @param  BuildingHttp  $building  Calls a piece of hardware inside the building.
     * @param  HardwareService  $hardware  Whether a piece is online.
     */
    public function __construct(
        private WebhookDeliveries $deliveries,
        private WebhookSubscriptions $subscriptions,
        private OutboundHttp $http,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private ConnectionResolverInterface $connections,
        private AuditPath $audit,
        private BuildingHttp $building,
        private HardwareService $hardware,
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
        $forHardware = $subscription->hardware_id !== null;
        if ($forHardware && ($subscription->address === null || ! $this->isOnline($subscription->hardware_id))) {
            $this->deliveries->failUnsent($delivery);
            $this->log->info('Webhook delivery not sent: its hardware has no address or is not online', $context);

            return null;
        }
        $address = $subscription->address ?? throw new \LogicException('A subscription an admin made has an address.');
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
            $answer = ($forHardware ? $this->building : $this->http)->post($address, $delivery->body, [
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
            $this->connections->connection()->transaction(function () use ($delivery, $status, $subscription, $sent, $address): void {
                $this->deliveries->recordAttempt($delivery, $status, WebhookDeliveryState::Delivered, null);
                if ($subscription->carries_personal_data) {
                    $this->audit->recordExport($subscription, self::peopleIn($sent), $address, [
                        'hook' => $delivery->hookName->value,
                        'webhookDeliveryId' => $delivery->publicId,
                    ]);
                }
            });
            $this->log->info('Webhook delivered', [...$context, 'status' => $status, 'waitedMs' => self::waitedMs($sent, $now)]);

            return null;
        }
        $why = $answer instanceof Refusal ? $answer->code->value : ($answer->failure ?? 'status');
        if ($attempt >= ($forHardware ? self::HARDWARE_TRIES : QueuePayloads::TRIES)) {
            $this->deliveries->recordAttempt($delivery, $status, WebhookDeliveryState::Failed, null);
            $this->log->warning('Webhook delivery failed for good', [...$context, 'status' => $status, 'reason' => $why, 'waitedMs' => self::waitedMs($sent, $now)]);

            return null;
        }
        $delay = QueuePayloads::BACKOFF_SECONDS[min($attempt, count(QueuePayloads::BACKOFF_SECONDS)) - 1];
        $next = $now->addSeconds($delay)->toDateTimeImmutable();
        $this->deliveries->recordAttempt($delivery, $status, WebhookDeliveryState::Waiting, $next);
        $this->log->warning('Webhook delivery failed, to be tried again', [...$context, 'status' => $status, 'reason' => $why, 'retryInSeconds' => $delay]);

        return $next;
    }

    /**
     * Whether a piece of hardware is online now, as its record and its key say (HW-1).
     *
     * @param  int  $hardwareKey  The piece's row key.
     */
    private function isOnline(int $hardwareKey): bool
    {
        $piece = Hardware::query()->whereKey($hardwareKey)->first();

        return $piece !== null && ($this->hardware->factsOf([$piece])[$piece->id] ?? null)?->state === HardwareState::Online;
    }

    /**
     * How long after a hook happened a try of its delivery was made, in milliseconds.
     *
     * @param  HookDelivery  $sent  The delivery.
     * @param  CarbonImmutable  $now  The moment of the try.
     */
    private static function waitedMs(HookDelivery $sent, CarbonImmutable $now): int
    {
        return (int) round(($now->getPreciseTimestamp(3) - CarbonImmutable::instance($sent->happenedAt)->getPreciseTimestamp(3)));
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
