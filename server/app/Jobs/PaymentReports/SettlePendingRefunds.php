<?php

declare(strict_types=1);

namespace App\Jobs\PaymentReports;

use App\Services\PaymentReports\RefundSettling;

/**
 * Every ten minutes, hands each refund that waits on its plugin back to the worker (docs/design.md PAY-10,
 * PAY-16): every refund pending at its payment company, every one sent longer ago than the setting with
 * no answer recorded, and every confirmed one the worker has not taken in that time, each stuck one reported
 * at error for an admin. It calls no plugin in the tick: it pushes the worker's own job for each. The payment
 * reports part's service provider schedules it.
 */
final readonly class SettlePendingRefunds
{
    /**
     * Push the work.
     *
     * @param  RefundSettling  $settling  Finds what waits and pushes its jobs.
     */
    public function handle(RefundSettling $settling): void
    {
        $settling->pushWaiting();
    }
}
