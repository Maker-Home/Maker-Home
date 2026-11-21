<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Models\People\Person;

/**
 * Who a read of items answers each offered price's checkout for (docs/design.md PAY-4): the buyer a
 * purchase started by the same caller would have, the person signed in, or nobody for a visitor and for
 * a key alone, as startItemPurchase treats each.
 */
final readonly class ItemBuyer
{
    /**
     * @param  ?Person  $person  The person signed in; null for a caller nobody signed in.
     */
    public function __construct(public ?Person $person) {}
}
