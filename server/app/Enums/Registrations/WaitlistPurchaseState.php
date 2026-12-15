<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * Where the purchase a place on a session's waitlist opened when it took its seat stands (docs/design.md
 * EVT-31), read from the purchase when asked and never stored.
 */
enum WaitlistPurchaseState: string
{
    /** It may still be paid or completed. */
    case Open = 'open';

    /** It was paid, or had nothing to pay, and the seat is the person's. */
    case Paid = 'paid';

    /** It ended without giving the seat: its time ran out, it was canceled, or what it bought could not be given. */
    case EndedUnpaid = 'endedUnpaid';
}
