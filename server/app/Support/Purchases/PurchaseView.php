<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Enums\Purchases\PurchaseState;
use App\Models\Purchases\Purchase;
use App\Support\Ledger\PricedLine;
use App\Support\PublicId;

/**
 * A purchase as read now (docs/design.md PAY-2): the record, where it stands, its lines as priced, each
 * agreement it asks with whether it is signed, the checkout last begun for it, what completing it made,
 * whether a charge for it is going through, whether the discount code kept with it is applied, for one that
 * could not be given, where its money is, and what of its buyer's credit comes off it.
 */
final readonly class PurchaseView
{
    /**
     * @param  Purchase  $purchase  The record.
     * @param  PurchaseState  $state  Where it stands, worked out now.
     * @param  list<PricedLine>  $lines  Its lines as priced.
     * @param  list<PurchaseAgreementState>  $agreements  Each agreement it asks, by agreement, then attendee.
     * @param  ?PublicId  $checkoutId  The checkout last begun for it; null for none.
     * @param  list<PurchaseMadeItem>  $made  What completing it made.
     * @param  bool  $paymentUnderWay  Whether a charge for it is ordered and not yet settled.
     * @param  bool  $discountCodeApplied  Whether a discount code is kept with it and its lines are priced
     *                                     with it; false where the code no longer holds and they are priced without it.
     * @param  ?PurchaseRefund  $refund  Where its money is, for one unfulfilled; null otherwise.
     * @param  int  $creditApplied  What of its buyer's credit comes off its total, in minor units.
     */
    public function __construct(
        public Purchase $purchase,
        public PurchaseState $state,
        public array $lines,
        public array $agreements,
        public ?PublicId $checkoutId,
        public array $made,
        public bool $paymentUnderWay,
        public bool $discountCodeApplied,
        public ?PurchaseRefund $refund,
        public int $creditApplied = 0,
    ) {}
}
