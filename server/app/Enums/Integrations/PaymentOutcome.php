<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * Where a charge or a refund stands at a payment company, in the system's own terms whatever the
 * payment company calls it (docs/design.md section 8.2).
 */
enum PaymentOutcome: string
{
    /**
     * It went through: for a refund, the money was given back; for a charge, the money was taken, or,
     * for one not captured, held on the method, which only its capture takes.
     */
    case Succeeded = 'succeeded';

    /** The payment company has it and has not said yet; it is read again later, never taken as failed. */
    case Pending = 'pending';

    /** The money did not move, for a reason of {@see PaymentFailureReason}. */
    case Failed = 'failed';
}
