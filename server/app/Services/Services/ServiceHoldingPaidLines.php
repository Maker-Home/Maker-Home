<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\Ledger\PaidLineHandler;
use App\Support\Ledger\PaidLine;

/**
 * What follows a line of a holding of an extra service paid in full (docs/design.md SVC-3, SVC-4, PAY-24;
 * decision 11 of the plan): the days it paid for are recorded as the holding's paid span, inside the
 * payment's transaction, so the holding is active the moment the payment is recorded, and its beginning
 * or renewal is announced. Registered for the type of line `serviceTerm`. It writes rows, announces and
 * pushes, and never refuses.
 */
final readonly class ServiceHoldingPaidLines implements PaidLineHandler
{
    /**
     * @param  ServiceHoldings  $holdings  Records the span.
     */
    public function __construct(private ServiceHoldings $holdings) {}

    /**
     * Record the span the line paid for.
     *
     * @param  PaidLine  $paid  The line paid in full.
     */
    #[\Override]
    public function paid(PaidLine $paid): void
    {
        $this->holdings->recordPaid($paid);
    }
}
