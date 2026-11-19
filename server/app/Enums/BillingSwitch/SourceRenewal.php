<?php

declare(strict_types=1);

namespace App\Enums\BillingSwitch;

/**
 * How the import source says a membership renews there (docs/design.md MIG-14, MIG-16), as its own record
 * of the membership last said: by itself, by hand, or nothing either way.
 */
enum SourceRenewal: string
{
    /** The source renews it automatically. */
    case Automatic = 'automatic';

    /** The source renews it only when the member pays by hand. */
    case ByHand = 'byHand';

    /** The source says nothing of how it renews, or gives no record of it. */
    case Unknown = 'unknown';
}
