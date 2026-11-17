<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Calendar;

use App\Support\Calendar\CalendarFeedLine;
use App\Support\Calendar\CalendarQuery;
use PHPUnit\Framework\TestCase;

final class CalendarFeedLineTest extends TestCase
{
    /** The server's address, as a browser reaches it. */
    private const string SERVER = 'https://server.example.org';

    /** A category's id, as the API gives one. */
    private const string CATEGORY = 'h4Tq9ZsLw2RxK7nVb5McJp';

    public function test_with_no_category_chosen_it_is_the_public_feed_alone(): void
    {
        $this->assertSame('https://server.example.org/api/v1/calendarFeed', CalendarFeedLine::href(self::SERVER, CalendarQuery::fromQuery([])));
        $this->assertSame('https://server.example.org/api/v1/calendarFeed', CalendarFeedLine::href(self::SERVER.'/', CalendarQuery::fromQuery(['show' => 'free', 'view' => 'week'])));
    }

    public function test_the_category_chosen_on_the_calendar_is_passed_on_and_nothing_else_of_its_address(): void
    {
        $query = CalendarQuery::fromQuery(['category' => self::CATEGORY, 'view' => 'month', 'show' => 'free']);

        $this->assertSame('https://server.example.org/api/v1/calendarFeed?categoryId='.self::CATEGORY, CalendarFeedLine::href(self::SERVER, $query));
    }
}
