<?php

declare(strict_types=1);

namespace App\Support\Hooks;

/**
 * The queues the hooks part pushes its jobs onto (docs/design.md INT-7): the fan-out of each hook and
 * each listener's run go on the job queue's default queue; each webhook delivery goes on a queue of its
 * own, which every worker takes from last (compose.yml), so the jobs waiting on the other queues are taken
 * first and an outside address that is slow or dead holds one worker for its time limit while the others
 * carry on. A test gives queues of its own, so that its worker takes only its own jobs.
 */
final readonly class HookQueue
{
    /** The queue of webhook deliveries, which every worker takes from last. */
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
