<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Calendar;

use App\Enums\CalendarSeats;
use App\Enums\CalendarShow;
use App\Enums\CalendarTone;
use App\Enums\CalendarView;
use App\Support\Calendar\CalendarEvent;
use App\Support\Calendar\CalendarQuery;
use PHPUnit\Framework\TestCase;

final class CalendarQueryTest extends TestCase
{
    /**
     * An event that matches the chips given.
     *
     * @param  list<CalendarShow>  $matches  The chips.
     */
    private static function event(array $matches): CalendarEvent
    {
        $starts = (new \DateTimeImmutable('now'))->setTime(18, 30);

        return new CalendarEvent('/events/x', 'Class', CalendarTone::Teaching, 'A class', $starts, $starts->modify('+150 minutes'), 'Room one', '5 seats left', CalendarSeats::Plenty, '$40', null, 'Register', true, matches: $matches);
    }

    /**
     * A month as an address writes it, counted from the clock.
     *
     * @param  int  $after  How many months after this one.
     */
    private static function month(int $after = 0): string
    {
        return (new \DateTimeImmutable('first day of this month'))->modify('+'.$after.' months')->format('Y-m');
    }

    public function test_an_address_with_nothing_asks_the_list_of_this_month_unfiltered(): void
    {
        $query = CalendarQuery::fromQuery([]);

        $this->assertSame(CalendarView::List, $query->view);
        $this->assertNull($query->month);
        $this->assertFalse($query->isFiltered());
        $this->assertSame([], $query->toQuery());
        $this->assertSame('/events', $query->link('/events'));
    }

    public function test_the_calendars_own_words_are_read_and_written_back_in_the_chips_order(): void
    {
        $month = self::month(2);
        $query = CalendarQuery::fromQuery(['view' => 'month', 'month' => $month, 'show' => 'free,classes,free', 'other' => 'kept out']);

        $this->assertSame(CalendarView::Month, $query->view);
        $this->assertSame($month, $query->month);
        $this->assertSame([CalendarShow::Classes, CalendarShow::Free], $query->show);
        $this->assertSame(['view' => 'month', 'month' => $month, 'show' => 'classes,free'], $query->toQuery());
        $this->assertSame('/events?view=month&month='.$month.'&show=classes%2Cfree', $query->link('/events'));
    }

    public function test_a_word_that_is_not_the_calendars_is_dropped(): void
    {
        $query = CalendarQuery::fromQuery(['view' => 'year', 'month' => substr(self::month(), 0, 4).'-13', 'show' => 'nothing,free']);

        $this->assertSame(CalendarView::List, $query->view);
        $this->assertNull($query->month);
        $this->assertSame([CalendarShow::Free], $query->show);
        $this->assertSame(CalendarView::List, CalendarQuery::fromQuery(['view' => ['month']])->view);
        $this->assertSame([], CalendarQuery::fromQuery(['show' => ['free']])->show);
    }

    public function test_a_chip_adds_or_drops_its_word_and_keeps_the_rest(): void
    {
        $month = self::month(1);
        $next = self::month(2);
        $query = new CalendarQuery(CalendarView::Week, $month, [CalendarShow::Free]);

        $this->assertSame([CalendarShow::Classes, CalendarShow::Free], $query->toggled(CalendarShow::Classes)->show);
        $this->assertSame([], $query->toggled(CalendarShow::Free)->show);
        $this->assertSame(CalendarView::Week, $query->toggled(CalendarShow::Classes)->view);
        $this->assertSame($month, $query->toggled(CalendarShow::Classes)->month);
        $this->assertSame([], $query->everything()->show);
        $this->assertSame(CalendarView::Month, $query->inView(CalendarView::Month)->view);
        $this->assertSame([CalendarShow::Free], $query->inMonth($next)->show);
        $this->assertSame($next, $query->inMonth($next)->month);
    }

    public function test_an_event_is_shown_when_it_matches_every_word_set(): void
    {
        $free = self::event([CalendarShow::Free]);
        $freeClass = self::event([CalendarShow::Classes, CalendarShow::Free]);

        $this->assertTrue((new CalendarQuery)->matches($free));
        $this->assertTrue(new CalendarQuery(show: [CalendarShow::Free])->matches($free));
        $this->assertFalse(new CalendarQuery(show: [CalendarShow::Free, CalendarShow::Classes])->matches($free));
        $this->assertTrue(new CalendarQuery(show: [CalendarShow::Free, CalendarShow::Classes])->matches($freeClass));
    }

    public function test_a_line_says_when_it_is_and_which_day_it_is_on(): void
    {
        $event = self::event([]);

        $this->assertSame('6:30 pm to 9:00 pm', $event->when());
        $this->assertSame($event->starts->format('Y-m-d'), $event->day());
    }
}
