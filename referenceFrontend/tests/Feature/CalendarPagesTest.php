<?php

declare(strict_types=1);

namespace Tests\Feature;

use Psr\Log\LoggerInterface;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\MemoryLogger;
use Tests\Support\PricingLevelAnswers;

/**
 * The calendar on the three pages that draw it, the visitor's home, the member's home and `/events`, fed
 * by listEvents and listEventCategories as scripted here on a mix shaped like what the organization runs:
 * an open night and a public meetup that a person just comes to, a class with two prices and a materials
 * fee, an online class, a class of four meetings, a night that was canceled and a fair at a place
 * elsewhere that a person just comes to; and for a member, the classes for members at the member's price. Every word of a line is
 * from the answer; each chip is passed to the server; nothing is filtered, counted or priced here; and a
 * calendar the server could not give says it cannot be shown, never that nothing is on. The month and
 * the week of a calendar that is not filtered draw each time an area is taken by a private event, as
 * listAreaBusyTimes answers it, as a block that says "Private event" and links to nothing.
 */
final class CalendarPagesTest extends PortalTestCase
{
    /** The two homes that draw the calendar, the visitor's and the member's. */
    private const array PAGES = ['/', '/portal'];

    /**
     * A moment some days on, at an hour, in the organization's time zone, which these tests keep as UTC.
     *
     * @param  int  $days  How many days after today.
     * @param  int  $hour  The hour.
     */
    private static function at(int $days, int $hour = 18): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+'.$days.' days')->setTime($hour, 0);
    }

    /**
     * The organization's two categories, as listEventCategories answers them.
     *
     * @return array<string, mixed>
     */
    private static function categories(): array
    {
        return A::list([C::listedCategory('category', 'Sample category'), C::listedCategory('other', 'Another category')]);
    }

    /**
     * The mix as listEvents answers it to a visitor: what anyone can come to, and the classes for everyone.
     *
     * @return list<array<string, mixed>>
     */
    private static function visitorsMix(): array
    {
        return [
            C::dropIn('openNight', 'Open night', self::at(1, 19)),
            C::event('twoPrices', 'Make and take one', self::at(2), ['pricingLevels' => PricingLevelAnswers::one(C::money(2000), C::money(3500), C::money(1500)), 'seats' => ['limit' => 3, 'left' => 3, 'standing' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null], 'asks' => [['type' => 'age', 'words' => 'Ages 16 and up'], ['type' => 'agreements', 'words' => 'You sign the liability waiver first.']]]),
            C::event('online', 'Online class one', self::at(2, 12), ['place' => ['type' => 'online', 'area' => null, 'address' => null, 'words' => null]]),
            C::dropIn('meetup', 'Meetup one', self::at(3), ['categories' => [C::category('other', 'Another category')]]),
            C::event('fourMeetings', 'Class of four meetings', self::at(4), ['categories' => [C::category('category', 'Sample category'), C::category('other', 'Another category')]], 4),
            C::dropIn('canceled', 'Canceled night', self::at(5), ['cancellation' => ['canceledAt' => self::at(-1)->format(C::MOMENT), 'reason' => 'A sample reason.']]),
            C::event('fair', 'Fair elsewhere', self::at(6, 10), [
                'etag' => '"rf65557562dfa356ca26777567666264c"',
                'type' => 'generalEvent',
                'course' => null,
                'registration' => 'none',
                'place' => ['type' => 'elsewhere', 'area' => null, 'address' => null, 'words' => 'At a hall across town'],
                'seats' => ['limit' => null, 'left' => null, 'standing' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
                'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null),
            ]),
        ];
    }

    /**
     * A class for members as listEvents answers it to a member: the member's price alone, free.
     *
     * @return array<string, mixed>
     */
    private static function membersClass(): array
    {
        return C::event('membersClass', 'Safety class one', self::at(2, 15), [
            'audience' => 'members',
            'pricingLevels' => PricingLevelAnswers::one(C::money(0), null, null),
            'seats' => ['limit' => 4, 'left' => 4, 'standing' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'priceFor' => 'member',
            'asks' => [['type' => 'membersOnly', 'words' => 'It is for members only.']],
        ]);
    }

    /**
     * Each event of a list, as a member reads it: the member's price is theirs.
     *
     * @param  list<array<string, mixed>>  $events  The events.
     * @return list<array<string, mixed>>
     */
    private static function asMember(array $events): array
    {
        return array_map(static fn (array $event): array => ['priceFor' => 'member'] + $event, $events);
    }

    /**
     * A page with the popovers of its month's days taken out, which list the events of each day again.
     *
     * @param  string  $html  The page.
     */
    private static function withoutPopovers(string $html): string
    {
        return (string) preg_replace('#<div class="mh-popover[^"]*"[^>]*>.*?</div>#s', '', $html);
    }

    /**
     * The query of the last call to listEvents.
     *
     * @return array<string, string>
     */
    private function lastListed(): array
    {
        $calls = array_values(array_filter($this->api->callsTo('GET', '/api/v1/events'), static fn (array $call): bool => ! isset($call['query']['mine'])));
        $this->assertNotSame([], $calls, 'The calendar asked the server; the card of registrations asks for the member\'s own apart.');

        return $calls[count($calls) - 1]['query'];
    }

    public function test_on_the_mix_a_visitors_home_shows_what_a_person_just_comes_to_and_the_classes_with_both_prices(): void
    {
        $this->api->respond('GET', '/api/v1/eventCategories', 200, self::categories());
        $this->api->respond('GET', '/api/v1/events', 200, A::list(self::visitorsMix()));

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSeeInOrder(['Everything', 'Classes', 'No sign-up needed', 'Free', 'Sample category', 'Another category']);
        $response->assertSeeInOrder(['Drop-in', 'Open night', '7:00 pm to 9:00 pm · Area one', 'Free', 'No sign-up needed', 'Details']);
        $response->assertSeeInOrder(['Sample category', 'Make and take one', '6:00 pm to 8:00 pm · Area one', 'Ages 16 and up', '$35', 'members $20', '3 seats left', 'Details']);
        $response->assertDontSee('You sign the liability waiver first.');
        $response->assertSeeInOrder(['Online class one', '12:00 pm to 2:00 pm · Online']);
        $response->assertSeeInOrder(['Drop-in', 'Another category', 'Meetup one', 'No sign-up needed']);
        $response->assertSee('Class · 4 '.self::at(4)->format('l').'s');
        $response->assertSeeInOrder(['Drop-in', 'Canceled', 'Canceled night']);
        $response->assertSeeInOrder(['Fair elsewhere', 'At a hall across town', 'No sign-up needed']);
        $response->assertSee('mh-seats mh-seats--few', false);
        $html = self::withoutPopovers((string) $response->getContent());
        $this->assertSame(7, substr_count($html, '>Details</span>'), 'Every card has its one button, and it reads Details.');
        $this->assertSame(7, substr_count($html, 'data-mh-page>'));
        foreach (['Register', 'Join the waitlist', 'Mine', 'Ones I can take', 'Course', 'Safety class one', 'Nothing is on the calendar yet.'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $response->assertSee('data-testid="calendarMore"', false);
        $this->assertSame([], array_diff_key($this->lastListed(), ['from' => true, 'until' => true, 'limit' => true, 'coming' => true]), 'With no chip on, nothing is filtered.');
        $this->assertSame('true', $this->lastListed()['coming'], 'The list asks the server for only what is not over.');
    }

    public function test_the_list_asks_for_what_is_coming_and_a_month_and_a_week_for_the_whole_of_their_days(): void
    {
        $this->get('/')->assertOk();
        $this->assertSame('true', $this->lastListed()['coming'] ?? null);
        $this->asANewRequest();
        $this->get('/?view=month')->assertOk();
        $this->assertArrayNotHasKey('coming', $this->lastListed());
        $this->asANewRequest();
        $this->get('/?view=week')->assertOk();
        $this->assertArrayNotHasKey('coming', $this->lastListed());
    }

    public function test_the_list_runs_to_the_end_of_the_month_and_leads_on_to_the_month_after(): void
    {
        $response = $this->get('/');

        $query = $this->lastListed();
        $until = new \DateTimeImmutable($query['until']);
        $after = $until->modify('first day of next month');
        $response->assertSee('<a href="http://localhost/?month='.$after->format('Y-m').'" data-mh-target="calendarWhole">Show '.$after->format('F').'</a>', false);
        $this->assertSame($until->format('Y-m-t'), $until->format('Y-m-d'), 'The list ends on the last day of a month.');
        $this->asANewRequest();
        $this->get('/?month='.$after->format('Y-m'))->assertOk();
        $this->assertSame([$after->format('Y-m-01'), $after->format('Y-m-t')], [$this->lastListed()['from'], $this->lastListed()['until']]);
        $this->asANewRequest();
        $this->get('/?view=week')->assertOk()->assertDontSee('data-testid="calendarMore"', false);
    }

    public function test_each_chip_is_passed_to_the_server_and_what_it_answers_is_drawn(): void
    {
        $this->api->respond('GET', '/api/v1/eventCategories', 200, self::categories());
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::dropIn('openNight', 'Open night', self::at(1, 19))]));

        $response = $this->get('/?show=noSignUp');

        $response->assertOk()->assertSee('Open night');
        $this->assertMatchesRegularExpression('#<a class="mh-chip" href="http://localhost/" data-mh-target="calendarWhole"\s+aria-current="true"\s*>No sign-up needed</a>#', (string) $response->getContent());
        $this->assertSame('none', $this->lastListed()['registration']);

        $this->api->respond('GET', '/api/v1/eventCategories', 200, self::categories());
        $this->asANewRequest();
        $this->get('/?show=classes,free&category='.A::id('other'))->assertOk();
        $query = $this->lastListed();
        $this->assertSame(['class', 'true', A::id('other')], [$query['type'], $query['free'], $query['categoryId']]);

        $this->api->respond('GET', '/api/v1/eventCategories', 200, self::categories());
        $this->asANewRequest();
        $this->get('/?category='.A::id('notOffered'))->assertOk()->assertDontSee('notOffered');
        $this->assertArrayNotHasKey('categoryId', $this->lastListed(), 'A category the organization does not offer is not passed on.');
    }

    public function test_a_filter_the_server_matches_nothing_to_offers_everything_again_on_each_page(): void
    {
        foreach (self::PAGES as $page) {
            if ($page === '/portal') {
                $this->signInAsMember();
            }

            $response = $this->get($page.'?show=free');

            $response->assertOk()->assertSee('No results.')->assertSee('Show everything')->assertDontSee('Nothing is on the calendar yet.');
            $this->assertSame('true', $this->lastListed()['free']);
        }
    }

    public function test_each_page_says_the_calendar_cannot_be_shown_when_the_server_does_not_answer_and_never_that_nothing_is_on(): void
    {
        $this->api->respond('GET', '/api/v1/events', 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));

        $response = $this->get('/');

        $response->assertOk()->assertSee('The calendar cannot be shown now. The member system is busy. Try again in a minute.');
        $response->assertDontSee('Nothing is on the calendar yet.')->assertDontSee('No results.');
        $this->signInAsMember();
        $this->get('/portal')->assertOk()->assertSee('The calendar cannot be shown now. The member system is busy.')->assertSee('data-testid="standing"', false);
    }

    public function test_an_answer_the_frontend_cannot_read_is_a_calendar_that_cannot_be_shown_now(): void
    {
        $this->api->respondOutsideTheContract('GET', '/api/v1/events', 200, ['items' => 'not a list']);

        $this->get('/')->assertOk()->assertSee('The calendar cannot be shown now. Try again in a minute.')->assertDontSee('Nothing is on the calendar yet.');
    }

    public function test_categories_that_cannot_be_read_leave_out_their_chips_and_the_calendar_still_shows(): void
    {
        $this->api->respond('GET', '/api/v1/eventCategories', 503, A::refusal('unavailable'));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::dropIn('openNight', 'Open night', self::at(1, 19))]));

        $response = $this->get('/');

        $response->assertOk()->assertSee('Open night')->assertSeeInOrder(['Everything', 'Classes', 'No sign-up needed', 'Free']);
        $response->assertDontSee('>Sample category</a>', false);
    }

    public function test_a_member_sees_the_classes_for_members_and_their_own_price_as_the_server_answers_on_their_home(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/eventCategories', 200, self::categories());
        $this->api->respond('GET', '/api/v1/events', 200, A::list([self::membersClass(), ...self::asMember(self::visitorsMix())]));

        $response = $this->get('/portal');

        self::assertPortalPage($response);
        $response->assertSeeInOrder(['Safety class one', 'Free', '4 seats left', 'Details']);
        $html = (string) $response->getContent();
        $free = substr($html, (int) strpos($html, 'Safety class one'));
        $this->assertStringNotContainsString('member price', substr($free, 0, (int) strpos($free, '4 seats left')), 'A member who pays nothing reads "Free" alone, with no label under it.');
        $response->assertDontSee('It is for members only.');
        $response->assertSeeInOrder(['Make and take one', '$20.00', 'member price']);
        $response->assertDontSee('members $20');
        $response->assertSee('>Mine</a>', false);
        $response->assertDontSee('Ones I can take');
    }

    public function test_every_page_follows_the_servers_pages_and_draws_each_event_once(): void
    {
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::event('first', 'The first page\'s class', self::at(1))], 'nextPage'));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::event('second', 'The second page\'s class', self::at(2))]));

        $response = $this->get('/');

        $response->assertSeeInOrder(['The first page\'s class', 'The second page\'s class']);
        $this->assertSame('nextPage', $this->lastListed()['cursor']);
    }

    public function test_a_class_of_several_meetings_is_listed_once_and_marked_on_each_of_its_days_in_the_month(): void
    {
        $first = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('first day of this month')->setTime(18, 0);
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::event('series', 'A class of three', $first, [], 3)]));

        $html = self::withoutPopovers((string) $this->get('/?view=month')->assertOk()->getContent());

        $this->assertSame(3, substr_count($html, '>A class of three</a>'), 'The big month draws it on each of its days.');
        $this->assertStringContainsString('Class · 3 '.$first->format('l').'s', $html, 'The list on a phone draws it once, with its count.');
        $this->assertSame(1, substr_count($html, 'class="mh-event"'));
    }

    public function test_the_month_asks_for_the_busy_times_of_its_span_and_draws_private_event_in_the_days_box_with_no_link(): void
    {
        $first = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('first day of this month');
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::event('class', 'A sample class', $first->modify('+2 days')->setTime(18, 0))]));
        $this->api->respond('GET', '/api/v1/areaBusyTimes', 200, A::list([C::busyTime('Wood shop', $first->modify('+3 days')->setTime(9, 0))]));

        $html = self::withoutPopovers((string) $this->get('/?view=month')->assertOk()->getContent());

        $calls = $this->api->callsTo('GET', '/api/v1/areaBusyTimes');
        $this->assertCount(1, $calls);
        $this->assertSame([$this->lastListed()['from'], $this->lastListed()['until']], [$calls[0]['query']['from'], $calls[0]['query']['until']], 'It asks the span the events are asked for.');
        $this->assertStringContainsString('<span class="mh-month__event mh-month__event--busy" title="9:00 am to 12:00 pm · Wood shop" data-testid="calendarMonthBusy">Private event<span class="visually-hidden"> 9:00 am to 12:00 pm · Wood shop</span></span>', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="calendarBusy"'), 'The list on a phone draws it too.');
        $this->assertDoesNotMatchRegularExpression('#<a[^>]*>\s*Private event#', $html, 'It is no link.');
        $this->assertSame(1, substr_count($html, 'data-mh-page>A sample class</a>'));
    }

    public function test_the_week_draws_the_block_with_its_time_and_area_not_a_link_among_the_days_events_in_order_of_start(): void
    {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTime(0, 0);
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::event('morning', 'Morning class', $today->setTime(8, 0)), C::event('evening', 'Evening class', $today->setTime(18, 0))]));
        $this->api->respond('GET', '/api/v1/areaBusyTimes', 200, A::list([C::busyTime('Wood shop', $today->setTime(12, 0))]));

        $html = (string) $this->get('/?view=week')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#Morning class.*<div class="mh-event mh-event--busy" data-testid="calendarBusy">\s*<span class="mh-event__body">\s*<span class="mh-event__title">Private event</span>\s*<span class="mh-event__meta">12:00 pm to 3:00 pm · Wood shop</span>\s*</span>\s*</div>.*Evening class#s', $html);
    }

    public function test_the_list_draws_the_block_for_a_private_event_among_the_days_events(): void
    {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTime(0, 0);
        $this->api->respond('GET', '/api/v1/areaBusyTimes', 200, A::list([C::busyTime('Wood shop', $today->setTime(12, 0))]));

        $this->get('/')->assertOk()->assertSee('Private event')->assertSee('Wood shop');
    }

    public function test_a_filtered_calendar_never_asks_for_the_busy_times(): void
    {
        $this->get('/?view=month&show=free')->assertOk();
        $this->get('/?view=week&show=classes')->assertOk();
        $this->get('/?show=free')->assertOk();

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/areaBusyTimes'));
    }

    public function test_busy_times_that_cannot_be_read_draw_the_events_and_no_block_and_are_logged(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTime(18, 0);
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::event('class', 'A sample class', $today)]));
        $this->api->respond('GET', '/api/v1/areaBusyTimes', 503, A::refusal('unavailable'));

        $response = $this->get('/?view=week')->assertOk();

        $response->assertSee('A sample class')->assertDontSee('Private event');
        $this->assertTrue($log->has('warning', 'The busy times of areas could not be read'));
    }

    public function test_a_span_with_blocks_alone_draws_no_empty_state(): void
    {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTime(9, 0);
        $this->api->respond('GET', '/api/v1/areaBusyTimes', 200, A::list([C::busyTime('Wood shop', $today)]));

        $this->get('/?view=week')->assertOk()->assertSee('Private event')->assertDontSee('Nothing is on the calendar yet.');
    }

    public function test_the_row_of_chips_puts_the_words_first_then_the_categories_most_used_first_kept_to_one_line_behind_more(): void
    {
        $this->api->respond('GET', '/api/v1/eventCategories', 200, A::list([C::listedCategory('few', 'Few events', 1), C::listedCategory('many', 'Many events', 5), C::listedCategory('none', 'No events'), C::listedCategory('some', 'Some events', 3)]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::dropIn('openNight', 'Open night', self::at(1, 19))]));

        $response = $this->get('/?category='.A::id('none'));

        $response->assertOk()->assertSeeInOrder(['Everything', 'Classes', 'No sign-up needed', 'Free', 'Many events', 'Some events', 'Few events', 'No events', 'More']);
        $html = (string) $response->getContent();
        $this->assertMatchesRegularExpression('#<nav class="mh-chips mh-chips--one-row mh-calendar__chips" aria-label="Show in Upcoming"\s*data-mh-chips-row\s*>#', $html, 'The row is kept to one line by its script.');
        $this->assertMatchesRegularExpression('#<a class="mh-chip" href="http://localhost/" data-mh-target="calendarWhole"\s+aria-current="true"\s*>No events</a>#', $html, 'The chosen category is marked, so the script keeps it on the line.');
        $this->assertStringContainsString('<button type="button" class="mh-chip mh-chips__more" aria-expanded="false" hidden data-mh-chips-more>More</button>', $html, 'More is drawn hidden, so with script off every chip shows and no button does nothing.');
    }

    public function test_a_day_of_the_month_with_events_holds_a_popover_listing_them_with_its_button_drawn_hidden(): void
    {
        $day = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('first day of this month')->modify('+2 days');
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::event('morning', 'Morning class', $day->setTime(10, 0)), C::dropIn('evening', 'Evening meetup', $day->setTime(19, 0))]));

        $html = (string) $this->get('/?view=month')->assertOk()->getContent();

        $id = 'calendarMonthDay'.$day->format('Ymd');
        $words = $day->format('l j F');
        $this->assertStringContainsString('<td  data-mh-popover-host="'.$id.'" >', $html, 'The day is the popover\'s host.');
        $this->assertStringContainsString('<button type="button" class="mh-popover__button mh-month__more" popovertarget="'.$id.'" aria-label="2 events on '.$words.'" hidden data-mh-popover-button>2</button>', $html);
        $this->assertMatchesRegularExpression('#<div class="mh-popover mh-month__popover" data-testid="calendarDayPopover" id="'.$id.'" popover role="group" aria-label="'.$words.'" data-mh-popover>\s*<p class="mh-popover__title">'.$words.'</p>\s*<ul class="mh-popover__list">\s*<li><a href="http://localhost/events/'.A::id('morning').'" data-mh-page>Morning class</a> <span class="mh-popover__note">10:00 am to 12:00 pm</span></li>\s*<li><a href="http://localhost/events/'.A::id('evening').'" data-mh-page>Evening meetup</a> <span class="mh-popover__note">7:00 pm to#', $html);
        $this->assertSame(1, substr_count($html, 'data-mh-popover-host='), 'Only the day with events has one.');
    }
}
