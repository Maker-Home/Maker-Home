<?php

declare(strict_types=1);

namespace App\Enums\Purchases;

use App\Contracts\Purchases\PurchaseType as PurchaseTypeInterface;
use App\Support\Purchases\PurchaseTypes;

/**
 * Which type of thing a purchase buys (docs/design.md PAY-2): each value is answered by one class of the
 * part that sells it, added to {@see PurchaseTypes} from that part's service provider
 * ({@see PurchaseTypeInterface}).
 */
enum PurchaseType: string
{
    /** Seats at an event, for the buyer and the people they bring (EVT-3). */
    case EventRegistration = 'eventRegistration';

    /** A membership on a plan, from its first term (MEM-4). */
    case Membership = 'membership';

    /** A donation given at the donate page, which buys from nothing, so its subject is null (PAY-18). */
    case Donation = 'donation';
}
