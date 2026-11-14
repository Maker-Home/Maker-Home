<?php

declare(strict_types=1);

namespace App\Support\Payments;

/**
 * The queue the payments part pushes its calls to a payment company onto (docs/design.md PAY-16, PAY-24;
 * decision 31 of the plan): carrying out a charge, removing a saved method and reading a method handed
 * over. One call can hold its worker for the whole of the guard's limit, so these calls have a worker of
 * their own, and a payer watching the checkout page never waits behind an import run or a slow job on
 * the default queue. A test gives a queue of its own, so that its worker takes only its own jobs.
 */
final readonly class PaymentsQueue
{
    /** The queue of calls to a payment company, which its own worker drains. */
    public const string PROVIDER_CALLS = 'providerCalls';

    /**
     * @param  string  $name  The queue of calls to a payment company.
     */
    public function __construct(public string $name = self::PROVIDER_CALLS) {}
}
