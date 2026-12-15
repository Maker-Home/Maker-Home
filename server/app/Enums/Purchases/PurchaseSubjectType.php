<?php

declare(strict_types=1);

namespace App\Enums\Purchases;

/**
 * What a purchase buys from (docs/design.md PAY-2).
 */
enum PurchaseSubjectType: string
{
    /** A session, whose seats it buys. */
    case Event = 'event';

    /** A plan, whose membership it buys. */
    case Plan = 'plan';

    /** An item of the Store, at one of its prices. */
    case Item = 'item';
}
