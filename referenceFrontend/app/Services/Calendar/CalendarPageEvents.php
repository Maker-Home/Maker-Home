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
 * (docs/design.md POR-8). What the calendar asks for is kept as it asks, before its answer comes, so the
 * card knows at once whether to ask for its own beside it. Nothing is kept past the request, and nothing
 * here filters what the calendar shows.
 */
final class CalendarPageEvents
{
    /** What the calendar's address asked; null where no calendar was asked for. */
    private ?CalendarQuery $query = null;

    /** The days it asked for; null where no calendar was asked for. */
    private ?CalendarSpan $span = null;

    /** @var ?list<CalendarEvent> The events the server answered, every page read, in its order; null until they are read. */
    private ?array $events = null;

    /**
     * Keep what the calendar asks for, as it asks, before its answer: a card of the same page then knows
     * whether that answer can hold what it draws ({@see self::mayHoldOwnFrom()}), and asks for its own with
     * the calendar where it cannot.
     *
     * @param  CalendarQuery  $query  What the calendar's address asks.
     * @param  CalendarSpan  $span  The days it asks for.
     */
    public function asked(CalendarQuery $query, CalendarSpan $span): void
    {
        $this->query = $query;
        $this->span = $span;
        $this->events = null;
    }

    /**
     * Keep the events the calendar read, for what it asked ({@see self::asked()}).
     *
     * @param  list<CalendarEvent>  $events  The events the server answered, in its order.
     */
    public function keep(array $events): void
    {
        $this->events = $events;
    }

    /**
     * Whether the calendar asked for what can hold the first events from today that the person holds a
     * registration for, as {@see self::ownFrom()} reads them, by what it asked alone: its list of this
     * month from today, filtered by nothing but Mine. Where it cannot, the server is to be asked.
     *
     * @param  \DateTimeImmutable  $today  Today, in the organization's time zone.
     */
    public function mayHoldOwnFrom(\DateTimeImmutable $today): bool
    {
        $query = $this->query;

        return $query !== null && $this->span !== null && $query->view === CalendarView::List && $query->category === null
            && array_diff(array_map(static fn (CalendarShow $word): string => $word->value, $query->show), [CalendarShow::Mine->value]) === []
            && $this->span->fromDay() === $today->format(CalendarSpan::DAY);
    }

    /**
     * The first events from today that the person signed in holds a registration for, in the server's order,
     * as `listEvents` with `coming` and `mine` from today would answer them first; null where the calendar
     * cannot say so for sure, and the server is to be asked.
     *
     * The calendar's list of this month asks from today with `coming`, as that call does, and the server
     * places each event by its first meeting from that day, so the person's events within the calendar's
     * days are the first of theirs over any longer span. That holds only where the calendar was asked for
     * nothing else but Mine ({@see self::mayHoldOwnFrom()}), where it was read, and where the person is
     * answered the events for members, which the server answers to a member (an event's `priceFor`) or
     * lists under Mine to anyone.
     *
     * @param  \DateTimeImmutable  $today  Today, in the organization's time zone.
     * @param  int  $count  How many are asked for.
     * @return ?list<CalendarEvent>
     */
    public function ownFrom(\DateTimeImmutable $today, int $count): ?array
    {
        if ($this->events === null || $this->query === null || ! $this->mayHoldOwnFrom($today)) {
            return null;
        }
        $mine = $this->query->shows(CalendarShow::Mine);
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
