<?php

declare(strict_types=1);

namespace App\Enums\Purchases;

use App\Contracts\Purchases\PurchaseType as PurchaseTypeInterface;
use App\Support\Purchases\PurchaseTypes;

/**
 * Which type of thing a purchase buys (docs/design.md PAY-2): each value is answered by one session of the
 * part that sells it, added to {@see PurchaseTypes} from that part's service provider
 * ({@see PurchaseTypeInterface}).
 */
enum PurchaseType: string
{
    /** Seats at a session, for the buyer and the people they bring (EVT-3). */
    case SessionRegistration = 'registration';

    /** A membership on a plan, from its first term (MEM-4). */
    case Membership = 'membership';

    /** An item of the Store bought with a card entered, a donation among them: its subject is the item (POR-20, PAY-18). */
    case Item = 'item';
    /** The difference a change of a registration to a dearer pricing level costs: its subject is the session (EVT-44). */
    case SessionPricingLevelChange = 'sessionPricingLevelChange';
}
