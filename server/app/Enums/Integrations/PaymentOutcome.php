<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * Where a charge or a refund stands at a payment provider, in the system's own terms whatever the
 * provider calls it (docs/design.md section 8.2).
 */
enum PaymentOutcome: string
{
    /** The money moved: taken for a charge, given back for a refund. */
    case Succeeded = 'succeeded';

    /** The provider has it and has not said yet; it is read again later, never taken as failed. */
    case Pending = 'pending';

    /** The money did not move, for a reason of {@see PaymentFailureReason}. */
    case Failed = 'failed';
}
