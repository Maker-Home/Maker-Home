<?php

declare(strict_types=1);

namespace App\Http\Resources\RecurringItems;

use App\Http\Resources\Payments\PaymentsCharge;

/**
 * A take of an item, as the API gives it (docs/design.md SVC-2, SVC-3, PAY-16, PAY-18): the recurring
 * item, or none for a price paid once, which holds nothing, and the charge ordered for it, not yet settled,
 * which the client reads until it is; none where it was priced at nothing or given without charge. Should
 * the charge fail or be dropped, the take is undone: the recurring item ends, and what was owed is voided.
 */
final readonly class ItemTaken
{
    /**
     * @param  ?RecurringItem  $recurringItem  The recurring item; null for a price paid once.
     * @param  ?PaymentsCharge  $charge  The charge ordered for it; null for none.
     */
    public function __construct(
        public ?RecurringItem $recurringItem,
        public ?PaymentsCharge $charge,
    ) {}
}
