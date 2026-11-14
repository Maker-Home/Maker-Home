<?php

declare(strict_types=1);

namespace App\Jobs\Payments;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Payments\ChargeWorker;

/**
 * Carry out one charge (docs/design.md PAY-16): pushed in the transaction that ordered it, onto the queue
 * of calls to a payment company, pushed again a little later by the worker when the company could not
 * take it now, and pushed again by the job that settles charges for one sent long ago or pending. It
 * carries the charge's id and how many times in a row it was put back, and nothing else: no token and no
 * amount. A run twice charges once, since the worker holds the charge's lock and calls under the charge's
 * own key.
 */
final class CarryOutCharge extends QueuedJob
{
    /**
     * @param  string  $chargeId  The charge's public id.
     * @param  int  $putBacks  How many times in a row the worker put it back as ordered and pushed it
     *                         again soon; 0 where it was ordered or pushed by the settling job.
     */
    public function __construct(public readonly string $chargeId, public readonly int $putBacks = 0) {}

    /**
     * Work the charge as far as it goes now.
     *
     * @param  ChargeWorker  $worker  Carries it out.
     */
    public function handle(ChargeWorker $worker): void
    {
        $worker->carryOut($this->chargeId, $this->putBacks);
    }
}
