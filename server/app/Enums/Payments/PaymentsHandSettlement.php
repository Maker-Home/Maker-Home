<?php

declare(strict_types=1);

namespace App\Enums\Payments;

/**
 * What an admin settling a stuck charge by hand states that the payment company's own records show of it
 * (docs/design.md PAY-16).
 */
enum PaymentsHandSettlement: string
{
    /** The company took the money: the payment is recorded exactly as the worker would have recorded it. */
    case Taken = 'taken';

    /** The company took nothing: the charge is recorded as failed, and its lines can be paid again. */
    case NotTaken = 'notTaken';
}
