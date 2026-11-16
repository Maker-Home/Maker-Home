<?php

declare(strict_types=1);

namespace App\Enums\Checkouts;

use App\Support\Checkouts\CheckoutPurposes;

/**
 * What a checkout is for (decision 24 of the plan): the part that starts a checkout names its purpose,
 * and once it is paid that part makes its records through what it registered for the purpose
 * ({@see CheckoutPurposes}). A part that starts checkouts of its own adds its case here.
 */
enum CheckoutPurpose: string
{
    /** Paying invoices already raised, which the payment pays: nothing more is made. */
    case Invoices = 'invoices';

    /** Saving a payment method, charging nothing. */
    case SavedMethod = 'savedMethod';

    /** Paying one purchase, whose invoice and records are made when its charge succeeds (PAY-2). */
    case Purchase = 'purchase';
}
