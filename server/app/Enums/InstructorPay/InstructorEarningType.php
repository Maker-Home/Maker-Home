<?php

declare(strict_types=1);

namespace App\Enums\InstructorPay;

/**
 * The type of a line of what an instructor earned for a class (docs/design.md INS-4, INS-5).
 */
enum InstructorEarningType: string
{
    /** What the instructor earned, worked out when the class's attendance was submitted. */
    case Pay = 'pay';

    /** A difference added to an earning: worked out again after a fact changed, or the treasurer's change of the amount, with a reason. */
    case Correction = 'correction';
}
