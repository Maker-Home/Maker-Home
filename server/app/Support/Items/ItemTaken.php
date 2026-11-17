<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Models\Items\RecurringItem;
use App\Models\Payments\Charge;

/**
 * A take of an item made (docs/design.md SVC-2, SVC-3, PAY-18): the recurring item, or none for a price
 * paid once, which holds nothing, and the charge ordered for it, or none where the price quote priced it at
 * nothing or it was given without charge.
 */
final readonly class ItemTaken
{
    /**
     * @param  ?RecurringItem  $holding  The recurring item; null for a price paid once.
     * @param  ?Charge  $charge  The charge ordered for it; null for none.
     */
    public function __construct(
        public ?RecurringItem $holding,
        public ?Charge $charge,
    ) {}
}
