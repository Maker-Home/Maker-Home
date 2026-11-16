<?php

declare(strict_types=1);

namespace App\Enums\Recovery;

/**
 * Where a request that a person save a payment method stands (docs/design.md PAY-49): worked out when
 * asked, from the person's saved methods, and never stored.
 */
enum RecoveryMethodRequestState: string
{
    /** The person has saved no method since they were asked. */
    case Pending = 'pending';

    /** The person saved a method after they were asked, by any route. */
    case Saved = 'saved';
}
