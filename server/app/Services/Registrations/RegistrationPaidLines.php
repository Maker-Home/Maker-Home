<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Ledger\PaidLineHandler;
use App\Support\Ledger\PaidLine;

/**
 * What follows a line of a registration for a session paid in full (docs/design.md EVT-3, PAY-24; proposal
 * N4 of the plan): once every line of the registration is paid, it is confirmed, inside the payment's
 * transaction, and its confirming is announced; and once every line of the invoice of a change to a dearer
 * pricing level paid with the saved method is paid, the registration takes the new level (EVT-44).
 * Registered for the types of line `classSeat` and `materialsFee`. It writes rows, announces and pushes,
 * and never refuses.
 */
final readonly class RegistrationPaidLines implements PaidLineHandler
{
    /**
     * @param  Registrations  $registrations  Confirms the registration.
     * @param  PricingLevelChanges  $changes  Takes the level a change paid for.
     */
    public function __construct(
        private Registrations $registrations,
        private PricingLevelChanges $changes,
    ) {}

    /**
     * Confirm the registration the line belongs to, where it is paid whole, and take the level a change
     * paid with the saved method bought, where its invoice is paid whole.
     *
     * @param  PaidLine  $paid  The line paid in full.
     */
    #[\Override]
    public function handlePaid(PaidLine $paid): void
    {
        $this->registrations->recordPaid($paid);
        $this->changes->recordPaid($paid);
    }
}
