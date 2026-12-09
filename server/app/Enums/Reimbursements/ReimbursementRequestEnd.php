<?php

declare(strict_types=1);

namespace App\Enums\Reimbursements;

/**
 * How a reimbursement request ended (docs/design.md PAY-74, PAY-76), kept once when it ends.
 */
enum ReimbursementRequestEnd: string
{
    /** The treasurer approved it, for the amount asked or another: it wrote a line owed to its person, or a credit. */
    case Approved = 'approved';

    /** The treasurer declined it, with a reason its person was told. */
    case Declined = 'declined';

    /** Its person withdrew it while it waited. */
    case Withdrawn = 'withdrawn';
}
