<?php

declare(strict_types=1);

namespace App\Http\Resources\Payments;

use App\Http\Resources\Memberships\Money;

/**
 * A payment of an older invoice by its payer's saved method, as the API gives it (docs/design.md PAY-16,
 * PAY-32): what of the payer's credit was spent on it first, and the charge ordered for what the credit
 * left, not yet settled, which the client reads until it is; none where the credit paid it in full. A charge
 * already under way for it is answered as it is, with no credit spent.
 */
final readonly class PaymentsInvoicePayment
{
    /**
     * @param  ?PaymentsCharge  $charge  The charge ordered for what the credit left; null where the credit paid it in full.
     * @param  Money  $creditApplied  What of the payer's credit was spent on it; 0 where none was, or a charge already under way is answered.
     */
    public function __construct(
        public ?PaymentsCharge $charge,
        public Money $creditApplied,
    ) {}
}
