<?php

declare(strict_types=1);

namespace App\Support\Hooks;

/**
 * The queues the hooks part pushes its jobs onto (docs/design.md INT-7): the fan-out of each hook and
 * each listener's run go on the job queue's default queue, which the worker drains; each webhook delivery
 * goes on a queue of its own, drained by a worker of its own, so an outside address that is slow or dead
 * holds only the workers that call out and never the ones every internal job needs. A test gives queues
 * of its own, so that its worker takes only its own jobs.
 */
final readonly class HookQueue
{
    /** The queue of webhook deliveries, which its own worker drains. */
    public const string DELIVERIES = 'webhookDeliveries';

    /**
     * @param  string  $name  The queue of fan-outs and listeners.
     * @param  string  $deliveries  The queue of webhook deliveries.
     */
    public function __construct(
        public string $name = 'default',
        public string $deliveries = self::DELIVERIES,
    ) {}
}
