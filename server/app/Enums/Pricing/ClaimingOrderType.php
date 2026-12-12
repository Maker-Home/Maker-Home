<?php

declare(strict_types=1);

namespace App\Enums\Pricing;

use App\Support\Pricing\ClaimingOrders;

/**
 * The types of order that claim a use of a discount code (docs/design.md PAY-17; the plan's decision 11).
 * A claim names its order's type beside the order's own reference, and the part that makes orders of a
 * type registers how that type answers whether an order is still live ({@see ClaimingOrders}), so the
 * claim of an order that was dropped, failed or abandoned stops counting as a use without anything
 * sweeping it. `mh stubs waiting` names a type no part has registered.
 */
enum ClaimingOrderType: string
{
    /**
     * A purchase (R617): it claims the code kept with it when its charge is ordered, or when it is completed
     * with nothing to pay, and holds the use while it is open or completed.
     */
    case Purchase = 'purchase';

    /** A member's registration for an event, which the registrations part registers how to answer for. */
    case EventRegistration = 'eventRegistration';
}
