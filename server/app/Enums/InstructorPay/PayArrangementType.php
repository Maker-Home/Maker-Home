<?php

declare(strict_types=1);

namespace App\Enums\InstructorPay;

/**
 * How the instructors of a class are paid (docs/design.md INS-3): the type of a pay arrangement, on a
 * course for every class of it or on one class. A class with no arrangement of its own and none on its
 * course has none set, which is not the same as `none`.
 */
enum PayArrangementType: string
{
    /** Nothing is owed: the class is taught unpaid. */
    case None = 'none';

    /** A set amount, for the class or for each meeting of it. */
    case Flat = 'flat';

    /** An amount for each hour, the hours scheduled or the hours really taught, each instructor paid for their own hours. */
    case Hourly = 'hourly';

    /** An amount for each person who showed up. */
    case PerAttendee = 'perAttendee';

    /** A percent of the class fees really collected, after refunds, with or without the materials fee. */
    case FeePercent = 'feePercent';

    /**
     * Whether an arrangement of this type states an amount of money.
     */
    public function hasAmount(): bool
    {
        return in_array($this, [self::Flat, self::Hourly, self::PerAttendee], true);
    }
}
