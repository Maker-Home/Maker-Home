<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * How a payment provider takes a payer's details at a checkout (docs/design.md PAY-2, section 8.2):
 * always in fields it serves or on its own page, so no card reaches the system (PAY-1). A provider's
 * manifest names the one it uses, as `presents`.
 */
enum PaymentPresentationKind: string
{
    /** Its own fields, mounted on the checkout page by its scripts and its small script of its own. */
    case Fields = 'fields';

    /** Its own page, which the payer is sent to and comes back from. */
    case Redirect = 'redirect';
}
