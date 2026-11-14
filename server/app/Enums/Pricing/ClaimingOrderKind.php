<?php

declare(strict_types=1);

namespace App\Enums\Pricing;

use App\Support\Pricing\ClaimingOrders;

/**
 * The kinds of order that claim a use of a discount code (docs/design.md PAY-17; the plan's decision 11).
 * A claim names its order's kind beside the order's own reference, and the part that makes orders of a
 * kind registers how that kind answers whether an order is still live ({@see ClaimingOrders}), so the
 * claim of an order that was dropped, failed or abandoned stops counting as a use without anything
 * sweeping it. `mh seams waiting` names a kind no part has registered.
 */
enum ClaimingOrderKind: string
{
    /** The order of a charge for invoices of the ledger, which the charger of payments makes. */
    case Charge = 'charge';
}
