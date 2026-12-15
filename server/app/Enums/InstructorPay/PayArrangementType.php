<?php

declare(strict_types=1);

namespace App\Enums\InstructorPay;

/**
 * How the instructors of a session are paid (docs/design.md INS-3): the type of a pay arrangement, on a
 * program for every session of it or on one session. A session with no arrangement of its own and none on its
 * program has none set, which is not the same as `none`.
 */
enum PayArrangementType: string
{
    /** Nothing is owed: the session is taught unpaid. */
    case None = 'none';

    /** A set amount, for the session. */
    case Flat = 'flat';

    /** An amount for each hour, the hours scheduled or the hours really taught, each instructor paid for their own hours. */
    case Hourly = 'hourly';

    /** An amount for each person who showed up. */
    case PerAttendee = 'perAttendee';

    /** A percent of the session fees really collected, after refunds, with or without the materials fee. */
    case FeePercent = 'feePercent';

    /**
     * Whether an arrangement of this type states an amount of money.
     */
    public function hasAmount(): bool
    {
        return in_array($this, [self::Flat, self::Hourly, self::PerAttendee], true);
    }
}
