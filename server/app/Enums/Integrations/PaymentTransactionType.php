<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * What one of a payment company's own transactions was, as a plugin that lists them one by one reports it
 * (docs/design.md PAY-14): money taken, or money given back.
 */
enum PaymentTransactionType: string
{
    /** Money taken from a payer. */
    case Charge = 'charge';

    /** Money given back, from a charge where the payment company names one, or a credit that names none. */
    case Refund = 'refund';
}
