<?php

declare(strict_types=1);

namespace App\Jobs\Hooks;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Hooks\HookFanOut;

/**
 * The job that fans one hook out (docs/design.md INT-7): pushed by the announcer in the transaction of
 * the change, it gives each listener and each subscription that chose the hook a job of its own.
 */
final class FanOutHook extends QueuedJob
{
    /**
     * @param  string  $hookId  The hook's public id in the outbox.
     */
    public function __construct(public readonly string $hookId) {}

    /**
     * Fan it out, unless it has been.
     *
     * @param  HookFanOut  $fanOut  The fan-out.
     *
     * @throws \JsonException When the stored payload is not JSON.
     */
    public function handle(HookFanOut $fanOut): void
    {
        $fanOut->fanOut($this->hookId);
    }
}
