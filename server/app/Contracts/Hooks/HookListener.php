<?php

declare(strict_types=1);

namespace App\Contracts\Hooks;

use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookListeners;

/**
 * What a part does when a hook is announced (docs/design.md INT-7): a listener, registered for one hook
 * in the part's own service provider through {@see HookListeners}.
 *
 * Each listener runs in a worker as a job of its own, after the change behind the hook is committed, with
 * its own tries and growing delays, so one that fails neither holds up another nor fails the operation
 * that announced. Delivery is at least once: a listener can be given the same hook twice, and must leave
 * things as one run would. It takes its collaborators by its constructor.
 */
interface HookListener
{
    /**
     * Act on one hook.
     *
     * @param  HookAnnouncement  $hook  The hook: its name, id, payload, request and who caused it.
     *
     * @throws \Throwable Anything it throws makes the job try again later, then fail for good.
     */
    public function handle(HookAnnouncement $hook): void;
}
