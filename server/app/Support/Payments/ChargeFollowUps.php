<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Payments\Charge;
use App\Services\Payments\ChargeWorker;

/**
 * What follows a charge's outcome, by what ordered it (docs/design.md PAY-21, PAY-34; decision 32 of the
 * plan): the part that orders charges of an origin registers here, from its own service provider's
 * `boot()`, what it does when one ends, so it acts on a failure (a recovery case opened for each thing on
 * the charge) or on a success. The {@see ChargeWorker} tells the follow-up in the transaction that records
 * the outcome, so the outcome and what follows it commit together, or neither does. A follow-up writes
 * records, announces hooks and pushes jobs; it never calls a provider, and never the notifier, which
 * refuses inside a transaction. An origin nobody registered has nothing follow.
 */
final class ChargeFollowUps
{
    /** @var array<string, \Closure(Charge): void> What follows an outcome, by the origin's value. */
    private array $followUps = [];

    /**
     * Register what follows the charges of an origin.
     *
     * @param  PaymentsChargeOrigin  $origin  What ordered them.
     * @param  \Closure(Charge): void  $followUp  Told each charge once it is succeeded, failed or dropped, inside that transaction.
     *
     * @throws \LogicException When the origin is registered already.
     */
    public function add(PaymentsChargeOrigin $origin, \Closure $followUp): void
    {
        if (isset($this->followUps[$origin->value])) {
            throw new \LogicException("What follows a charge of origin {$origin->value} is registered twice.");
        }
        $this->followUps[$origin->value] = $followUp;
    }

    /**
     * Tell the follow-up of a charge's origin how it ended.
     *
     * @param  Charge  $charge  The charge, settled.
     */
    public function tell(Charge $charge): void
    {
        $followUp = $this->followUps[$charge->origin->value] ?? null;
        if ($followUp !== null) {
            $followUp($charge);
        }
    }

    /**
     * The origins registered, in the order they were.
     *
     * @return list<PaymentsChargeOrigin>
     */
    public function origins(): array
    {
        return array_map(static fn (string $origin): PaymentsChargeOrigin => PaymentsChargeOrigin::from($origin), array_keys($this->followUps));
    }
}
