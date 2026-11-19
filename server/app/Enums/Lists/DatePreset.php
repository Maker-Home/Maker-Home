<?php

declare(strict_types=1);

namespace App\Enums\Lists;

/**
 * A range of whole days asked for by name, in place of its first and last day (docs/design.md ADM-1,
 * REP-3, REP-5): counted back from today in the organization's time zone when a list is read, or from
 * the day a report is run for, so a saved view or a schedule of "this month" covers the month it is
 * read in. Each value's words say its first and its last day, both included.
 */
enum DatePreset: string
{
    /** Today alone. */
    case Today = 'today';

    /** The day before today alone. */
    case Yesterday = 'yesterday';

    /** Today and the 6 days before it. */
    case Last7Days = 'last7Days';

    /** Today and the 29 days before it. */
    case Last30Days = 'last30Days';

    /** Today's calendar month, from its first day to its last, the days still to come included. */
    case ThisMonth = 'thisMonth';

    /** The calendar month before today's, from its first day to its last. */
    case LastMonth = 'lastMonth';

    /**
     * The first and the last day it covers, both included, for a day taken as today: found by calendar
     * arithmetic alone, so no clock and no time zone enters.
     *
     * @param  string  $today  The day taken as today, `Y-m-d`.
     * @return array{0: string, 1: string} The first day and the last, `Y-m-d`.
     *
     * @throws \InvalidArgumentException When the day is not `Y-m-d`.
     */
    public function days(string $today): array
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $today, new \DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $today) {
            throw new \InvalidArgumentException("{$today} is not a day written Y-m-d.");
        }
        $first = $day->modify('first day of this month');
        [$from, $until] = match ($this) {
            self::Today => [$day, $day],
            self::Yesterday => [$day->modify('-1 day'), $day->modify('-1 day')],
            self::Last7Days => [$day->modify('-6 days'), $day],
            self::Last30Days => [$day->modify('-29 days'), $day],
            self::ThisMonth => [$first, $first->modify('last day of this month')],
            self::LastMonth => [$first->modify('-1 month'), $first->modify('-1 day')],
        };

        return [$from->format('Y-m-d'), $until->format('Y-m-d')];
    }
}
