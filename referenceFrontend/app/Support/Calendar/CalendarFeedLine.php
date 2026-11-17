<?php

declare(strict_types=1);

namespace App\Support\Calendar;

/**
 * The address the line "Add to your calendar" on the visitor's home leads to (docs/design.md EVT-14,
 * view public.calendarFeedLine): the server's own address of `readCalendarFeed`, which any calendar
 * program subscribes to, with the one category chosen on the calendar where one is chosen. The line is a
 * link and nothing here calls it. The server's public address is given, never built from the frontend's
 * own host (D138).
 */
final readonly class CalendarFeedLine
{
    /** The path of the public feed on the server. */
    public const string PATH = '/api/v1/calendarFeed';

    /** The words of the line. */
    public const string WORDS = 'Add to your calendar';

    /**
     * The feed's address for what the calendar shows.
     *
     * @param  string  $serverAddress  The server's address as a browser reaches it.
     * @param  CalendarQuery  $query  What the calendar's address asks, whose category is passed on.
     */
    public static function href(string $serverAddress, CalendarQuery $query): string
    {
        $address = rtrim($serverAddress, '/').self::PATH;

        return $query->category === null ? $address : $address.'?'.http_build_query(['categoryId' => $query->category]);
    }
}
