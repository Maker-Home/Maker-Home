<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Calendar;

use App\Support\Calendar\CalendarFeedLine;
use App\Support\Calendar\CalendarQuery;
use PHPUnit\Framework\TestCase;

/**
 * The calendar feed's line is the public feed alone with no category chosen, and passes on the category chosen and
 * nothing else of its address (EVT-14).
 */
final class CalendarFeedLineTest extends TestCase
{
    /** The public feed's address, as the organization's read gives it. */
    private const string FEED = 'https://server.example.org/api/v1/calendarFeed';

    /** A category's id, as the API gives one. */
    private const string CATEGORY = 'h4Tq9ZsL';

    public function test_with_no_category_chosen_it_is_the_public_feed_alone(): void
    {
        $this->assertSame(self::FEED, CalendarFeedLine::href(self::FEED, CalendarQuery::fromQuery([])));
        $this->assertSame(self::FEED, CalendarFeedLine::href(self::FEED, CalendarQuery::fromQuery(['show' => 'free', 'view' => 'week'])));
    }

    public function test_the_category_chosen_on_the_calendar_is_passed_on_and_nothing_else_of_its_address(): void
    {
        $query = CalendarQuery::fromQuery(['category' => self::CATEGORY, 'view' => 'month', 'show' => 'free']);

        $this->assertSame(self::FEED.'?categoryId='.self::CATEGORY, CalendarFeedLine::href(self::FEED, $query));
    }
}
