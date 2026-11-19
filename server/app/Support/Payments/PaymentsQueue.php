<?php

declare(strict_types=1);

namespace App\Support\Payments;

/**
 * The queue the payments part pushes its calls to a payment company onto (docs/design.md PAY-16, PAY-24;
 * decision 31 of the plan): carrying out a charge, removing a saved method and reading a method handed
 * over. Every worker takes from this queue first (compose.yml), so a payer watching the checkout page
 * waits behind no job of the other queues; one call can hold its worker for the whole of the guard's
 * limit while the others carry on. A test gives a queue of its own, so that its worker takes only its own
 * jobs.
 */
final readonly class PaymentsQueue
{
    /** The queue of calls to a payment company, which every worker takes from first. */
    public const string PLUGIN_CALLS = 'pluginCalls';

    /**
     * @param  string  $name  The queue of calls to a payment company.
     */
    public function __construct(public string $name = self::PLUGIN_CALLS) {}
}
