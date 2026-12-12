<?php

declare(strict_types=1);

namespace App\Contracts\Ledger;

use App\Services\Ledger\Ledger;

/**
 * What purchases open now hold of a payer's credit (docs/design.md PAY-32, PAY-41): a purchase begun at a
 * checkout holds what of its buyer's credit comes off it, so the checkout is for the rest, and nothing else
 * spends that credit or pays it out while the purchase is open or its charge is not settled. The ledger's
 * reader asks it before it counts a credit to spend. The purchases part answers it; the hold is written under
 * the payer's ledger lock ({@see Ledger::payerLock()}), so a reader under that lock can rely on it.
 */
interface CreditHolds
{
    /**
     * What the purchases open now hold of a payer's credit, in minor units: each no more than its total.
     *
     * @param  int  $payerKey  The payer's row key.
     * @param  ?int  $exceptPurchaseKey  The row key of a purchase whose hold is not counted, as the one being
     *                                   placed spends it; null for none.
     */
    public function getHeld(int $payerKey, ?int $exceptPurchaseKey = null): int;
}
