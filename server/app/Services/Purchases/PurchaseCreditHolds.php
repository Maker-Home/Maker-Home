<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\Ledger\CreditHolds;
use App\Services\Memberships\MembershipDays;

/**
 * What the purchases open now hold of a payer's credit (docs/design.md PAY-32, PAY-41): each purchase open now,
 * as {@see Purchases::openAt()} works it out, whose buyer is the payer, holds the least of what it kept at its
 * first checkout or its completion and its total as it is priced now. A purchase completed, canceled, run out
 * or ended unfulfilled holds nothing, so its credit is free again with no sweep. Nothing is stored beyond what
 * each purchase kept: the sum is worked out when asked, in one statement. While the migration that keeps the
 * hold is pending, nothing is held.
 */
final readonly class PurchaseCreditHolds implements CreditHolds
{
    /**
     * @param  MembershipDays  $days  The time now.
     * @param  PurchaseCreditColumn  $column  Whether a purchase keeps what it holds yet.
     */
    public function __construct(
        private MembershipDays $days,
        private PurchaseCreditColumn $column,
    ) {}

    /**
     * What the purchases open now hold of a payer's credit, in minor units.
     *
     * @param  int  $payerKey  The payer's row key.
     * @param  ?int  $exceptPurchaseKey  The row key of a purchase whose hold is not counted; null for none.
     */
    #[\Override]
    public function getHeld(int $payerKey, ?int $exceptPurchaseKey = null): int
    {
        if (! $this->column->isThere()) {
            return 0;
        }
        $open = Purchases::openAt($this->days->now())->where('buyer_person_id', $payerKey)->where('credit_applied', '>', 0);
        if ($exceptPurchaseKey !== null) {
            $open->whereKeyNot($exceptPurchaseKey);
        }

        return (int) $open->sum($open->getQuery()->raw('least(credit_applied, total_amount)'));
    }
}
