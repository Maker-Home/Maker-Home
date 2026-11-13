<?php

declare(strict_types=1);

namespace App\Jobs\Hooks;

use App\Contracts\Hooks\HookListener;
use App\Jobs\JobQueue\QueuedJob;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookListeners;

/**
 * One listener's run for one hook (docs/design.md INT-7): a job of its own, with the queue's tries and
 * growing delays, so a listener that throws is tried again later and then kept as a failed job, and
 * neither holds up another listener nor reaches the operation that announced.
 */
final class RunHookListener extends QueuedJob
{
    /**
     * @param  class-string<HookListener>  $listener  The listener's class.
     * @param  HookAnnouncement  $hook  The hook.
     */
    public function __construct(
        public readonly string $listener,
        public readonly HookAnnouncement $hook,
    ) {}

    /**
     * Run the listener.
     *
     * @param  HookListeners  $listeners  Makes the listener.
     *
     * @throws \Throwable Whatever the listener throws, for the queue to try again.
     */
    public function handle(HookListeners $listeners): void
    {
        $listeners->make($this->listener)->handle($this->hook);
    }
}
