<?php

declare(strict_types=1);

namespace App\Enums\Purchases;

/**
 * What completing a purchase made (docs/design.md PAY-2).
 */
enum PurchaseMadeType: string
{
    /** The invoice raised for what it bought. */
    case Invoice = 'invoice';

    /** A registration for an event. */
    case EventRegistration = 'eventRegistration';

    /** A membership. */
    case Membership = 'membership';

    /** A recurring item, made for a recurring price of an item. */
    case RecurringItem = 'recurringItem';
}
