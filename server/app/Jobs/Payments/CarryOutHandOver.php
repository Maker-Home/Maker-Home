<?php

declare(strict_types=1);

namespace App\Jobs\Payments;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Payments\MethodWorker;

/**
 * Read a method another payment company handed over, by its new token at its new payment company, and make it
 * the saved one or give it up (docs/design.md PAY-48): pushed in the transaction that recorded it, onto
 * the queue of calls to a payment company. It carries the waiting method's id and never its token.
 */
final class CarryOutHandOver extends QueuedJob
{
    /**
     * @param  string  $methodId  The waiting method's public id.
     */
    public function __construct(public readonly string $methodId) {}

    /**
     * Read it and settle it.
     *
     * @param  MethodWorker  $worker  Reads it.
     */
    public function handle(MethodWorker $worker): void
    {
        $worker->readHandOver($this->methodId);
    }
}
