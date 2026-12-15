<?php

declare(strict_types=1);

namespace App\Support\Calendar;

/**
 * What one page's calendar draws, as App\Services\Calendar\CalendarFeed read it from the server: the lines,
 * the times areas are taken by private sessions, the organization's categories for the chips, the address it
 * answers, today, and the link to the month after the list. `<x-calendar :feed="...">` takes it whole.
 */
final readonly class CalendarShown
{
    /**
     * The whole calendar, which a link of its own redraws in place: a chip, a view, an arrow of a month,
     * the month after the list and Show everything. Each leads back to the page with another query, and
     * the view changes how the whole of it is laid out.
     */
    public const string WHOLE = 'calendarWhole';

    /**
     * @param  list<CalendarSession>  $sessions  The lines, in the order the server listed them.
     * @param  list<array{id: string, name: string}>  $categories  The organization's categories, each a chip, the most used first.
     * @param  ?string  $unavailable  Null where the calendar was read; where it could not be, the server's
     *                                own words for why, or empty where it gave none.
     * @param  CalendarQuery  $query  What the address asks, with a category the organization does not
     *                                offer left out.
     * @param  \DateTimeImmutable  $today  Now, in the organization's time zone.
     * @param  string  $page  The page's own address, with no query, which every link of the calendar is.
     * @param  ?array{href: string, label: string}  $more  The link under the list to the month after the
     *                                                     last one listed; null where there is none.
     * @param  bool  $signedIn  Whether a person is signed in, for whom the chip Mine is drawn.
     * @param  list<CalendarBusyTime>  $busyTimes  The times areas are taken by private sessions, in the order
     *                                             the server listed them; none in the list of what is
     *                                             coming, on a filtered calendar, or where they could not
     *                                             be read.
     */
    public function __construct(
        public array $sessions,
        public array $categories,
        public ?string $unavailable,
        public CalendarQuery $query,
        public \DateTimeImmutable $today,
        public string $page,
        public ?array $more,
        public bool $signedIn = false,
        public array $busyTimes = [],
    ) {}
}
