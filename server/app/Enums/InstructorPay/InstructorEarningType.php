<?php

declare(strict_types=1);

namespace App\Enums\InstructorPay;

/**
 * The type of a line of what an instructor earned for a class (docs/design.md INS-4, INS-5, INS-10). A
 * reimbursement is money paid back against a receipt and not pay: the working out of what an instructor
 * earned reads the `pay` and `correction` lines alone.
 */
enum InstructorEarningType: string
{
    /** What the instructor earned, worked out when the class's attendance was submitted. */
    case Pay = 'pay';

    /** A difference added to an earning: worked out again after a fact changed, or the treasurer's change of the amount, with a reason. */
    case Correction = 'correction';

    /** Money paid back against a receipt, written by the treasurer's approval of a reimbursement request, or the negated amount of such a line, written by a void, naming it and saying why. Not pay. */
    case Reimbursement = 'reimbursement';

    /**
     * The types that are pay, which the working out of what an instructor earned reads.
     *
     * @return list<self>
     */
    public static function pay(): array
    {
        return [self::Pay, self::Correction];
    }
}
