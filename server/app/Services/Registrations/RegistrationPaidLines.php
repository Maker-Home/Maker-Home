<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Ledger\PaidLineHandler;
use App\Support\Ledger\PaidLine;

/**
 * What follows a line of a registration for an event paid in full (docs/design.md EVT-3, PAY-24; proposal
 * N4 of the plan): once every line of the registration is paid, it is confirmed, inside the payment's
 * transaction, and its confirming is announced. Registered for the types of line `classSeat` and
 * `materialsFee`. It writes rows, announces and pushes, and never refuses.
 */
final readonly class RegistrationPaidLines implements PaidLineHandler
{
    /**
     * @param  Registrations  $registrations  Confirms the registration.
     */
    public function __construct(private Registrations $registrations) {}

    /**
     * Confirm the registration the line belongs to, where it is paid whole.
     *
     * @param  PaidLine  $paid  The line paid in full.
     */
    #[\Override]
    public function paid(PaidLine $paid): void
    {
        $this->registrations->recordPaid($paid);
    }
}
