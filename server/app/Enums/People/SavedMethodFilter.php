<?php

declare(strict_types=1);

namespace App\Enums\People;

/**
 * Which people a list keeps by the payment method their renewals are charged to (docs/design.md PAY-49,
 * PAY-20, R173, R669): so an admin finds whom to ask to save one. A method can be charged when its
 * payment company's plugin is installed, fits and takes ongoing work, as the billing schedule asks before
 * it charges one; a plugin that is closing still charges the methods it keeps.
 */
enum SavedMethodFilter: string
{
    /** No saved payment method that can be charged now: none saved, or one whose payment company's plugin cannot charge it. */
    case None = 'none';

    /** A saved payment method that can be charged now. */
    case Chargeable = 'chargeable';

    /** A saved payment method kept by a payment company whose plugin is closing, which still charges it until the member saves another. */
    case AtClosingPlugin = 'atClosingPlugin';
}
