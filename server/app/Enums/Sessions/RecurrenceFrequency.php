<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * How often a session recurs (docs/design.md EVT-15), the calendar standard's frequencies that the
 * organization offers, each repeated every so many of them.
 */
enum RecurrenceFrequency: string
{
    /** Every so many days. */
    case Daily = 'daily';

    /** Every so many weeks, on chosen weekdays. */
    case Weekly = 'weekly';

    /** Every so many months, on a day of the month or on a numbered weekday. */
    case Monthly = 'monthly';

    /** Every so many years, on the month and day of the session. */
    case Yearly = 'yearly';
}
