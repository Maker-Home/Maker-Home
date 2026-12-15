<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How the calendar is shown: the coming weeks as a list, a month of boxes, or one week. The list comes
 * first and is the default, since a few sessions a day read best one full line each.
 */
enum CalendarView: string
{
    case List = 'list';
    case Month = 'month';
    case Week = 'week';

    /**
     * What the link to the view says.
     */
    public function label(): string
    {
        return match ($this) {
            self::List => 'List',
            self::Month => 'Month',
            self::Week => 'Week',
        };
    }
}
