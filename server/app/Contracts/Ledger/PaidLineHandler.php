<?php

declare(strict_types=1);

namespace App\Contracts\Ledger;

use App\Services\Ledger\PaidLineHandlers;
use App\Support\Ledger\PaidLine;

/**
 * What follows when a line of one kind is paid in full (docs/design.md PAY-24, decision 11 of the plan):
 * a membership's paid span recorded, a service's, a plan change taking effect. The part that owns what a
 * kind of line is for registers one in {@see PaidLineHandlers}.
 *
 * It runs inside the transaction that records the payment, before the commit, so standing is good the
 * moment the payment is recorded, with no job to catch up. By then the provider has taken the money, so
 * it may not refuse: whatever could refuse was checked and reserved when the charge was ordered. It
 * writes records, announces hooks and pushes jobs; it never calls a provider, and never the notifier,
 * which refuses inside a transaction. A handler that still throws has its payment recorded again without
 * any handler, as a payment and a credit to the payer awaiting a decision. It runs once for a line,
 * when the line becomes paid in full, and never for a line an import brought.
 */
interface PaidLineHandler
{
    /**
     * Carry out what follows the line's payment.
     *
     * @param  PaidLine  $paid  The line paid in full, its invoice and the payment that finished it.
     */
    public function paid(PaidLine $paid): void;
}
