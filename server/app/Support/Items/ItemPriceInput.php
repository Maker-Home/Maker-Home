<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\ItemPriceTerm;

/**
 * One price an item is to be offered at (docs/design.md D307, SVC-1, SVC-3, PAY-18): how it is paid, and
 * its amount in minor units of the organization's currency, which is the one currency every price is in.
 */
final readonly class ItemPriceInput
{
    /**
     * @param  ItemPriceTerm  $term  Once, monthly or yearly.
     * @param  ?int  $amount  The amount of one term, nothing or more; null where the giver chooses it,
     *                        which only a donation's price may.
     */
    public function __construct(
        public ItemPriceTerm $term,
        public ?int $amount,
    ) {}
}
