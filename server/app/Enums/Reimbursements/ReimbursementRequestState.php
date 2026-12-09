<?php

declare(strict_types=1);

namespace App\Enums\Reimbursements;

/**
 * Where a reimbursement request stands (docs/design.md PAY-76, PAY-77, P6): waiting, or how it ended, or
 * voided where its approval was voided. Worked out from how it ended and from the line that voids its line or the
 * void of its credit, never stored apart.
 */
enum ReimbursementRequestState: string
{
    /** It waits for the treasurer to approve or decline it. */
    case Waiting = 'waiting';

    /** The treasurer approved it: its line is owed or paid, or its credit given. */
    case Approved = 'approved';

    /** The treasurer declined it, with a reason. */
    case Declined = 'declined';

    /** Its person withdrew it. */
    case Withdrawn = 'withdrawn';

    /** It was approved, and the approval was voided, by a negating line or by the void of its credit, with a reason. */
    case Voided = 'voided';

    /**
     * The state of a request as it ended, or of one that waits.
     *
     * @param  ?ReimbursementRequestEnd  $end  How it ended; null while it waits.
     * @param  bool  $voided  Whether its line or its credit is voided.
     */
    public static function of(?ReimbursementRequestEnd $end, bool $voided): self
    {
        return match (true) {
            $end === null => self::Waiting,
            $end === ReimbursementRequestEnd::Approved && $voided => self::Voided,
            default => self::from($end->value),
        };
    }
}
