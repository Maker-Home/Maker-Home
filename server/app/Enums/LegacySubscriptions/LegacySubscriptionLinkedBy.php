<?php

declare(strict_types=1);

namespace App\Enums\LegacySubscriptions;

/**
 * How a legacy subscription came to name its membership (docs/design.md PAY-53, PAY-55, MIG-36).
 */
enum LegacySubscriptionLinkedBy: string
{
    /** The import brought it, with the payment company's fields the source held. */
    case Import = 'import';

    /** A notice's payer email address matched exactly one person, and its id was kept. */
    case Email = 'email';

    /** An admin made it or linked it by hand. */
    case Admin = 'admin';
}
