<?php

declare(strict_types=1);

namespace App\Enums\InstructorPay;

/**
 * Which hours a pay arrangement by the hour counts (docs/design.md INS-2, INS-3).
 */
enum PaidHours: string
{
    /** The hours the meetings were scheduled for. */
    case Scheduled = 'scheduled';

    /** The hours really taught, from the times each instructor started and stopped, the scheduled time standing where one was not recorded. */
    case Taught = 'taught';
}
