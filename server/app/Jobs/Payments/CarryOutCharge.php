<?php

declare(strict_types=1);

namespace App\Jobs\Payments;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Payments\ChargeWorker;

/**
 * Carry out one charge (docs/design.md PAY-16): pushed in the transaction that ordered it, onto the queue
 * of calls to a payment company, and pushed again by the job that settles charges for one sent long ago
 * or pending. It carries the charge's id and nothing else: no token and no amount. A run twice charges
 * once, since the worker holds the charge's lock and calls under the charge's own key.
 */
final class CarryOutCharge extends QueuedJob
{
    /**
     * @param  string  $chargeId  The charge's public id.
     */
    public function __construct(public readonly string $chargeId) {}

    /**
     * Work the charge as far as it goes now.
     *
     * @param  ChargeWorker  $worker  Carries it out.
     */
    public function handle(ChargeWorker $worker): void
    {
        $worker->carryOut($this->chargeId);
    }
}
