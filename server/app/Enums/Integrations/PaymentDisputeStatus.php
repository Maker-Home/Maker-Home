<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * Where a payer's dispute of a charge stands, as a payment plugin reports it (docs/design.md PAY-11,
 * INT-16), in the system's own terms whatever the payment company calls it: the core tells money taken back
 * from money returned by it.
 */
enum PaymentDisputeStatus: string
{
    /** The payer disputed the charge with their bank; the money is held back or taken back while it is decided. */
    case Opened = 'opened';

    /** The dispute was decided for the organization: the money stays, or comes back. */
    case Won = 'won';

    /** The dispute was decided for the payer: the money went back to them. */
    case Lost = 'lost';
}
