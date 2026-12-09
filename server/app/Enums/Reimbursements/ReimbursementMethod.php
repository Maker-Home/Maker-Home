<?php

declare(strict_types=1);

namespace App\Enums\Reimbursements;

/**
 * How a reimbursement reaches its person (docs/design.md PAY-75): handed over outside the system and recorded,
 * or given as credit on their account. The person chooses one when asking, and the treasurer may change it at
 * approval.
 */
enum ReimbursementMethod: string
{
    /** Handed over by check, cash or transfer: the approval writes a line owed to the person, paid by the payment that pays instructors (INS-6). */
    case PaidOut = 'paidOut';

    /** Given as credit on the person's account, which comes off their next purchase or dues by itself (PAY-32). */
    case Credit = 'credit';
}
