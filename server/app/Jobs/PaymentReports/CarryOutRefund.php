<?php

declare(strict_types=1);

namespace App\Jobs\PaymentReports;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\PaymentReports\RefundWorker;

/**
 * Carry out one refund (docs/design.md PAY-10, PAY-16): pushed in the transaction that confirmed it, onto
 * the queue of calls to a payment company, and pushed again by the settling job and by a report of the
 * refund while it is not settled. It carries the order's id and nothing else.
 */
final class CarryOutRefund extends QueuedJob
{
    /**
     * @param  string  $refundOrderId  The order's public id.
     */
    public function __construct(public readonly string $refundOrderId) {}

    /**
     * Work the refund as far as it goes now.
     *
     * @param  RefundWorker  $worker  Carries it out.
     */
    public function handle(RefundWorker $worker): void
    {
        $worker->carryOut($this->refundOrderId);
    }
}
