<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\ApiClient\CalendarEvent;
use App\ApiClient\EventPriceFor;
use App\Enums\CalendarShow;
use App\Enums\CalendarView;
use App\Support\Calendar\CalendarQuery;
use App\Support\Calendar\CalendarSpan;

/**
 * The events the calendar of the page being drawn read ({@see CalendarFeed}), kept for that one request
 * so another part of the same page asks the server nothing it has already answered: the card "Yours" on
 * the member's home takes the person's next events from them where they are sure to be the same
 * (docs/design.md POR-8). Nothing is kept past the request, and nothing here filters what the calendar shows.
 */
final class CalendarPageEvents
{
    /** What the calendar's address asked; null where no calendar was read. */
    private ?CalendarQuery $query = null;

    /** The days it asked for; null where no calendar was read. */
    private ?CalendarSpan $span = null;

    /** @var list<CalendarEvent> The events the server answered, every page read, in its order. */
    private array $events = [];

    /**
     * Keep what the calendar read.
     *
     * @param  CalendarQuery  $query  What the calendar's address asked.
     * @param  CalendarSpan  $span  The days it asked for.
     * @param  list<CalendarEvent>  $events  The events the server answered, in its order.
     */
    public function keep(CalendarQuery $query, CalendarSpan $span, array $events): void
    {
        $this->query = $query;
        $this->span = $span;
        $this->events = $events;
    }

    /**
     * The first events from today that the person signed in holds a registration for, in the server's order,
     * as `listEvents` with `coming` and `mine` from today would answer them first; null where the calendar
     * cannot say so for sure, and the server is to be asked.
     *
     * The calendar's list of this month asks from today with `coming`, as that call does, and the server
     * places each event by its first meeting from that day, so the person's events within the calendar's
     * days are the first of theirs over any longer span. That holds only where the calendar was asked for
     * nothing else but Mine, and where the person is answered the events for members, which the server
     * answers to a member (an event's `priceFor`) or lists under Mine to anyone.
     *
     * @param  \DateTimeImmutable  $today  Today, in the organization's time zone.
     * @param  int  $count  How many are asked for.
     * @return ?list<CalendarEvent>
     */
    public function ownFrom(\DateTimeImmutable $today, int $count): ?array
    {
        $query = $this->query;
        if ($query === null || $this->span === null || $query->view !== CalendarView::List || $query->category !== null
            || array_diff(array_map(static fn (CalendarShow $word): string => $word->value, $query->show), [CalendarShow::Mine->value]) !== []
            || $this->span->fromDay() !== $today->format(CalendarSpan::DAY)) {
            return null;
        }
        $mine = $query->shows(CalendarShow::Mine);
        $own = [];
        foreach ($this->events as $event) {
            if ($event->yours?->registration === null) {
                continue;
            }
            if (! $mine && $event->priceFor !== EventPriceFor::Member) {
                return null;
            }
            $own[] = $event;
            if (count($own) === $count) {
                return $own;
            }
        }

        return null;
    }
}
