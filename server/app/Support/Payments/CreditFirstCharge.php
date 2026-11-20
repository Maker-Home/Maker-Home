<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Models\Payments\Charge;
use App\Services\Payments\CreditFirstCharges;

/**
 * What a charge of older lines ordered credit first came to ({@see CreditFirstCharges}): what of the payer's
 * credit was spent on the lines, and the charge ordered for what it left; none where the credit paid them
 * all.
 */
final readonly class CreditFirstCharge
{
    /**
     * @param  ?Charge  $charge  The charge ordered, or the one answered as already ordered or under way; null where the credit paid every line it charges.
     * @param  int  $creditApplied  What of the payer's credit was spent on the lines, in minor units; 0 for none.
     */
    public function __construct(
        public ?Charge $charge,
        public int $creditApplied,
    ) {}
}
