<?php

declare(strict_types=1);

namespace App\Jobs\Checkouts;

use App\Services\Checkouts\MethodCheckoutWorker;

/**
 * Every ten minutes, hands each checkout that saves a method and waits on its plugin back to the worker
 * (docs/design.md PAY-16; decision 31 of the plan): one completed and never sent, and one sent longer ago
 * than the setting with no answer recorded. It decides nothing and calls no plugin in the tick. A charge
 * of a checkout is settled with every other charge, by the payments part's own settling job. The
 * checkouts part's service provider schedules it.
 */
final readonly class SettleMethodCheckouts
{
    /**
     * Push the work.
     *
     * @param  MethodCheckoutWorker  $worker  Finds what waits and pushes its jobs.
     */
    public function handle(MethodCheckoutWorker $worker): void
    {
        $worker->pushWaiting();
    }
}
