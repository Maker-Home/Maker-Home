<?php

declare(strict_types=1);

namespace App\Enums\InstructorPay;

/**
 * How a reimbursement request ended (docs/design.md INS-9, INS-10), kept once when it ends.
 */
enum ReimbursementRequestEnd: string
{
    /** The treasurer approved it, for the amount asked or less: it wrote a line of the instructor's pay. */
    case Approved = 'approved';

    /** The treasurer declined it, with a reason the instructor was told. */
    case Declined = 'declined';

    /** The instructor withdrew it while it waited. */
    case Withdrawn = 'withdrawn';
}
