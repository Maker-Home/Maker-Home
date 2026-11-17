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

    /** A donation. */
    case Donation = 'donation';
}
