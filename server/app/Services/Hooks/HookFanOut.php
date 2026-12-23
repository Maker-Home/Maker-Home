<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Jobs\Hooks\DeliverWebhook;
use App\Jobs\Hooks\RunHookListener;
use App\Support\Hooks\HookListeners;
use App\Support\Hooks\HookQueue;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Fans one hook out, in a worker (INT-7, INT-8): a job for each listener a part
 * registered for it, and a delivery, with its job, for each subscription that holds and chose it, each
 * with its own tries, so one that fails holds up no other. A piece of hardware's own subscription is given
 * only a hook that names that piece (HW-7).
 *
 * It runs in one transaction with the hook's outbox row locked: the jobs and the deliveries are written
 * with the mark that it was fanned out, so a fan-out run again, or run twice at once, adds nothing.
 */
final readonly class HookFanOut
{
    /** @param  ConnectionResolverInterface  $connections  The transaction it runs in; its default connection is asked at each call. */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private HookOutbox $outbox,
        private HookListeners $listeners,
        private WebhookSubscriptions $subscriptions,
        private WebhookDeliveries $deliveries,
        private Dispatcher $bus,
        private HookQueue $queue,
        private LoggerInterface $log,
    ) {}

    /**
     * Fan one hook out, by its public id, unless it has been.
     *
     * @throws \JsonException When a stored payload or a body is not JSON.
     */
    public function fanOut(string $hookId): void
    {
        $this->connections->connection()->transaction(function () use ($hookId): void {
            $held = $this->outbox->lockForFanOut($hookId);
            if ($held === null) {
                return;
            }
            $hook = $held['hook'];
            $listeners = $this->listeners->of($hook->name);
            foreach ($listeners as $listener) {
                $this->bus->dispatch((new RunHookListener($listener, $hook))->onQueue($this->queue->name));
            }
            $subscriptions = $this->subscriptions->listeningTo($hook->name, $hook->ids['hardwareId'] ?? null);
            foreach ($subscriptions as $subscription) {
                $deliveryId = $this->deliveries->create($subscription, $held['rowId'], $hook);
                $this->bus->dispatch((new DeliverWebhook($deliveryId))->onQueue($this->queue->deliveries));
            }
            $this->outbox->markFannedOut($held['rowId']);
            $this->log->debug('Hook fanned out', ['hookId' => $hookId, 'hook' => $hook->name->value, 'listeners' => count($listeners), 'deliveries' => count($subscriptions)]);
        });
    }
}
