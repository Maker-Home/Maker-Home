<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Ledger\PaidLineHandler;
use App\Support\Ledger\PaidLine;

/**
 * What follows the charge line of a change of plan paid in full (docs/design.md MEM-7, PAY-40): the change
 * takes effect that day, inside the payment's transaction, so the membership is on the new plan the moment
 * the payment is recorded, and the change is announced. Registered for the type of line `planChangeCharge`.
 * It writes, announces, and never refuses.
 */
final readonly class PlanChangePaidLines implements PaidLineHandler
{
    /**
     * @param  MembershipPlanChanges  $changes  Applies the change.
     */
    public function __construct(private MembershipPlanChanges $changes) {}

    /**
     * Apply the change the line paid for.
     *
     * @param  PaidLine  $paid  The line paid in full.
     */
    #[\Override]
    public function handlePaid(PaidLine $paid): void
    {
        $this->changes->recordPaid($paid);
    }
}
