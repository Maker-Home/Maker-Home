<?php

declare(strict_types=1);

namespace App\Jobs\Payments;

use App\Services\Payments\ChargeSettling;

/**
 * Every ten minutes, hands each charge that waits on its plugin back to the worker (docs/design.md
 * PAY-16; decision 31 of the plan): every pending charge, every charge sent longer ago than the setting
 * with no answer recorded, and every order the worker has not taken in that time, an order made with the
 * payer there past its life among them; and the same for the removals of methods and the methods handed
 * over that wait. It decides nothing and calls no plugin in the tick: it pushes the worker's own job
 * for each, on the queue of calls to a payment company, and the worker, under each record's lock, settles
 * it by reading it at the payment company. The payments part's service provider schedules it.
 */
final readonly class SettlePendingCharges
{
    /**
     * Push the work.
     *
     * @param  ChargeSettling  $settling  Finds what waits and pushes its jobs.
     */
    public function handle(ChargeSettling $settling): void
    {
        $settling->pushWaiting();
    }
}
