<?php

declare(strict_types=1);

namespace App\Enums\InstructorPay;

/**
 * Where a line of what an instructor earned stands (docs/design.md INS-5, INS-6, P6): worked out from its
 * approval and its payments each time, never stored.
 */
enum InstructorEarningStatus: string
{
    /** Waiting for the treasurer's approval. */
    case Waiting = 'waiting';

    /** Approved by the treasurer, and on no payment that stands. */
    case Approved = 'approved';

    /** On a payment to the instructor that is not voided. */
    case Paid = 'paid';
}
