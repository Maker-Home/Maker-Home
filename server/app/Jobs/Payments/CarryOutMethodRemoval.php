<?php

declare(strict_types=1);

namespace App\Jobs\Payments;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Payments\MethodWorker;

/**
 * Remove a saved method's token at its payment company (docs/design.md PAY-9, PAY-47): pushed in the transaction
 * that ended the method, onto the queue of calls to a payment company, and pushed again by the job that
 * settles charges for one not yet done. It carries the removal's id and never the token.
 */
final class CarryOutMethodRemoval extends QueuedJob
{
    /**
     * @param  string  $removalId  The removal's public id.
     */
    public function __construct(public readonly string $removalId) {}

    /**
     * Carry the removal out as far as it goes now.
     *
     * @param  MethodWorker  $worker  Carries it out.
     */
    public function handle(MethodWorker $worker): void
    {
        $worker->remove($this->removalId);
    }
}
