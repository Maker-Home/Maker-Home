<?php

declare(strict_types=1);

namespace App\Jobs\Checkouts;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Checkouts\MethodCheckoutWorker;

/**
 * Complete one checkout that saves a method and charges nothing at its payment company (docs/design.md
 * PAY-9, section 8.2): pushed in the transaction that completed it, onto the queue of calls to a payment
 * company, and pushed again by the job that settles such checkouts for one sent long ago. It carries the
 * checkout's id and nothing else: never the payer's entry. A run twice saves once, since the worker holds
 * the checkout's lock and calls under a key made from its reference.
 */
final class CompleteMethodCheckout extends QueuedJob
{
    /**
     * @param  string  $checkoutId  The checkout's public id.
     */
    public function __construct(public readonly string $checkoutId) {}

    /**
     * Work the checkout as far as it goes now.
     *
     * @param  MethodCheckoutWorker  $worker  Carries it out.
     */
    public function handle(MethodCheckoutWorker $worker): void
    {
        $worker->carryOut($this->checkoutId);
    }
}
