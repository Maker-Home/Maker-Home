<?php

declare(strict_types=1);

namespace App\Contracts\Ledger;

use App\Services\Ledger\PaidLineHandlers;
use App\Support\Ledger\PaidLine;

/**
 * What follows when a line of one type is paid in full (docs/design.md PAY-24, decision 11 of the plan): a
 * membership's paid span recorded, a service's, a plan change taking effect. The part that owns what a
 * type of line is for registers one in {@see PaidLineHandlers}.
 *
 * A line is paid in full when nothing is owed of it and it was not voided whole: paid, waived, or
 * priced at nothing, so a term given free is recorded as one paid. It runs once for a line, inside the
 * transaction of the write that leaves it paid in full, under the payer's lock, before the commit: the
 * raising, a payment, credit spent, an amount waived, or a void of part of the line. So standing is good
 * the moment the line is paid in full, with no job to catch up. By then a payment company may have taken the
 * money, so it may not refuse: whatever could refuse was checked and reserved when the charge was ordered. It writes records,
 * announces hooks and pushes jobs; it never calls a plugin, and never the notifier, which refuses
 * inside a transaction. A handler that still throws under a payment has the payment recorded again
 * without any handler, as a payment and a credit to the payer awaiting a decision. It never runs for a
 * line an import brought, nor for a line voided whole; a line voided whole after it ran is given its money
 * back as credit and nothing it did is undone.
 */
interface PaidLineHandler
{
    /**
     * Carry out what follows the line, now paid in full.
     *
     * @param  PaidLine  $paid  The line paid in full, its invoice and the payment that paid it in full, where one did.
     */
    public function handlePaid(PaidLine $paid): void;
}
