<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Support\Memberships\Money;

/**
 * Where a payer's account stands, worked out from the ledger's rows (docs/design.md PAY-5, PAY-32,
 * PAY-41, P6): what they owe, how much of that is past its due day, and what they have in credit.
 */
final readonly class PayerBalance
{
    /**
     * @param  Money  $owed  What is still owed on every invoice to them.
     * @param  Money  $overdue  What of that is past its due day.
     * @param  Money  $inCredit  What they have in credit to spend: their credits less each use of them.
     * @param  Money  $awaitingDecision  Credit held for the treasurer's decision, which is not spent until then.
     */
    public function __construct(
        public Money $owed,
        public Money $overdue,
        public Money $inCredit,
        public Money $awaitingDecision,
    ) {}
}
