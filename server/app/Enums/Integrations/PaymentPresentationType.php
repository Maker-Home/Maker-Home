<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * How a payment company takes a payer's details at a checkout (PAY-2, docs/design.md section 8.2):
 * always in fields it serves or on its own page, so no card reaches the system (PAY-1). A plugin's
 * manifest names the one it uses, as `presents`.
 */
enum PaymentPresentationType: string
{
    /**
     * Its own fields, mounted on the checkout page by its scripts and its small script of its own. Its
     * company's script may still send the whole page away, so the checkout is given the way back where
     * the client gives one.
     */
    case Fields = 'fields';

    /** Its own page, which the payer is sent to and comes back from. */
    case Redirect = 'redirect';
}
