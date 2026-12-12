<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Ledger\PaidLineHandler;
use App\Support\Ledger\PaidLine;

/**
 * What follows a line of a holding of an extra item paid in full (docs/design.md SVC-3, SVC-4, PAY-24;
 * decision 11 of the plan): the days it paid for are recorded as the holding's paid span, inside the
 * payment's transaction, so the holding is active the moment the payment is recorded, and its beginning
 * or renewal is announced. Registered for the types of line `itemTerm` and `donation`; a line of a donation
 * that is not a recurring item's, as one given once is, has no span and is passed by. Every line of a
 * donation paid in full has its receipt sent ({@see DonationReceipts}). It writes rows, announces and
 * pushes, and never refuses.
 */
final readonly class RecurringItemPaidLines implements PaidLineHandler
{
    /**
     * @param  RecurringItems  $holdings  Records the span.
     * @param  DonationReceipts  $receipts  Sends a donation's receipt.
     */
    public function __construct(
        private RecurringItems $holdings,
        private DonationReceipts $receipts,
    ) {}

    /**
     * Record the span the line paid for, and push a donation's receipt.
     *
     * @param  PaidLine  $paid  The line paid in full.
     */
    #[\Override]
    public function handlePaid(PaidLine $paid): void
    {
        $this->holdings->recordPaid($paid);
        $this->receipts->paid($paid);
    }
}
