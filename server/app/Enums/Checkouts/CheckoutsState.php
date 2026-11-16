<?php

declare(strict_types=1);

namespace App\Enums\Checkouts;

/**
 * Where a checkout stands (docs/design.md PAY-2, PAY-24, section 8.2), derived from what it ordered and
 * never stored: open until the payer's entry completes it, or expired once the time the payment company
 * gave it has passed with no entry; then pending until the charge it ordered, or the saving of its method,
 * is settled at the payment company, and then succeeded, failed or dropped. A checkout that failed may be
 * tried again with a fresh presentation until it expires.
 */
enum CheckoutsState: string
{
    /** Begun at the payment company, and waiting for the payer's entry. */
    case Open = 'open';

    /** Not completed by the time the payment company gave it, so it can no longer be paid. A new one is started. */
    case Expired = 'expired';

    /** Completed with the payer's entry, and not yet settled at the payment company. */
    case Pending = 'pending';

    /** Paid, or its method saved. */
    case Succeeded = 'succeeded';

    /** The payment company declined it, or could not save its method; nothing was taken. It may be tried again. */
    case Failed = 'failed';

    /** Nothing was taken and nothing more happens to it: the payer was away past its life, or what it paid is owed no more. */
    case Dropped = 'dropped';
}
