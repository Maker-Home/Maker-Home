<?php

declare(strict_types=1);

namespace App\Support\Hooks;

/**
 * The queue the hooks part pushes its jobs onto (docs/design.md INT-7): the fan-out of each hook, each
 * listener's run and each webhook delivery. It is the job queue's default queue, which the worker drains;
 * a test gives a queue of its own, so that its worker takes only its own jobs.
 */
final readonly class HookQueue
{
    /**
     * @param  string  $name  The queue's name.
     */
    public function __construct(public string $name = 'default') {}
}
