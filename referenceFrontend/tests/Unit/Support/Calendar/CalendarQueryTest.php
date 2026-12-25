<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Calendar;

use App\Enums\CalendarShow;
use App\Enums\CalendarView;
use App\Support\Calendar\CalendarQuery;
use App\Support\Ids;
use PHPUnit\Framework\TestCase;

/**
 * The calendar's query: an empty address asks this month unfiltered, the calendar's own words are read and written back
 * in the chips' order, a word or an id that is not the calendar's is dropped, and a chip adds or drops its word and
 * keeps the rest.
 */
final class CalendarQueryTest extends TestCase
{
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
        $this->assertSame('/sessions', $query->link('/sessions'));
    }

    public function test_the_calendars_own_words_are_read_and_written_back_in_the_chips_order(): void
    {
        $month = self::month(2);
        $query = CalendarQuery::fromQuery(['view' => 'month', 'month' => $month, 'show' => 'free,classes,free', 'other' => 'kept out']);

        $this->assertSame(CalendarView::Month, $query->view);
        $this->assertSame($month, $query->month);
        $this->assertSame([CalendarShow::Classes, CalendarShow::Free], $query->show);
        $this->assertSame(['view' => 'month', 'month' => $month, 'show' => 'classes,free'], $query->toQuery());
        $this->assertSame('/sessions?view=month&month='.$month.'&show=classes%2Cfree', $query->link('/sessions'));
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

    public function test_one_category_is_asked_at_a_time_by_its_id_and_an_id_that_is_not_one_is_dropped(): void
    {
        $first = str_repeat('a', Ids::LENGTH);
        $second = str_repeat('B', Ids::LENGTH);
        $query = CalendarQuery::fromQuery(['category' => $first, 'show' => 'noSignUp']);

        $this->assertSame($first, $query->category);
        $this->assertTrue($query->isFiltered());
        $this->assertSame(['show' => 'noSignUp', 'category' => $first], $query->toQuery());
        $this->assertSame($second, $query->toggledCategory($second)->category);
        $this->assertNull($query->toggledCategory($first)->category);
        $this->assertSame([CalendarShow::NoSignUp], $query->toggledCategory($first)->show);
        $this->assertNull($query->everything()->category);
        $this->assertNull($query->withoutCategory()->category);
        $this->assertSame([CalendarShow::NoSignUp], $query->withoutCategory()->show);
        $this->assertSame($first, $query->inMonth(self::month(1))->category);
        $this->assertSame($first, $query->toggled(CalendarShow::Free)->category);
        $this->assertNull(CalendarQuery::fromQuery(['category' => 'not an id'])->category);
        $this->assertNull(CalendarQuery::fromQuery(['category' => [$first]])->category);
    }
}
