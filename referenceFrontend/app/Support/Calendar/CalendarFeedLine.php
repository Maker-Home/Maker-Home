<?php

declare(strict_types=1);

namespace App\Support\Calendar;

/**
 * The address the line "Add to your calendar" under the visitor's calendar leads to (docs/design.md EVT-14,
 * view public.calendarFeedLine): the address of the public calendar feed as the organization's read gives
 * it (`calendarFeedAddress`), which any calendar program subscribes to, with the one category chosen on the
 * calendar where one is chosen. The line is a link and nothing here calls it. The address is the server's
 * whole, never built from the frontend's own host or the address it reaches the server by (D138).
 */
final readonly class CalendarFeedLine
{
    /** The words of the line. */
    public const string WORDS = 'Add to your calendar';

    /**
     * The feed's address for what the calendar shows.
     *
     * @param  string  $feedAddress  The public feed's address, as the organization's read gives it.
     * @param  CalendarQuery  $query  What the calendar's address asks, whose category is passed on.
     */
    public static function href(string $feedAddress, CalendarQuery $query): string
    {
        if ($query->category === null) {
            return $feedAddress;
        }

        return $feedAddress.(str_contains($feedAddress, '?') ? '&' : '?').http_build_query(['categoryId' => $query->category]);
    }
}
