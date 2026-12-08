<?php

declare(strict_types=1);

namespace Tests\Feature\PublicEvents;

use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * An event's picture on the pages people see (docs/design.md EVT-1, EVT-38), drawn from the URL the API
 * gives (<x-picture>): under the title on the event's own page, with the Open Graph tags that let a place
 * that shows a link draw it, and small beside each line of the calendar's list. A visitor's pages and the
 * tags draw from the public address, the one the server hands to each place, and the tags are written for
 * an event open to everyone alone. A signed-in person's pages draw through the pictures' one address, by
 * their own credentials, so a member draws the picture of an event for members. An event answered in its
 * short form has none, and the month and the week draw none.
 */
final class EventPicturePageTest extends PortalTestCase
{
    /** The picture as every answer of the event carries it. */
    private const array PICTURE = ['width' => 640, 'height' => 360];

    /**
     * A drop-in in a few days, with the picture or without.
     *
     * @param  bool  $withPicture  Whether it has one.
     * @return array<string, mixed>
     */
    private static function openNight(bool $withPicture): array
    {
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(19, 0);

        return C::dropIn('openNight', 'Open night', $starts, $withPicture ? ['picture' => ['id' => A::id('nightPic'), 'etag' => '"r0febe1f6f1be271a71a7211f6dd7d48c"', 'url' => 'https://server.example.org/api/v1'.self::address(), ...self::PICTURE]] : []);
    }

    /** The picture's public address, the API's path under the frontend's, the one the server hands to each place. */
    private static function address(): string
    {
        return '/events/'.A::id('openNight').'/pictures/'.A::id('nightPic');
    }

    /** The picture's address through the pictures' one address, read by a signed-in person's own credentials. */
    private static function sessionAddress(): string
    {
        return '/photos'.self::address();
    }

    /**
     * The drop-in for members, answered whole with its picture, as the server answers a member.
     *
     * @return array<string, mixed>
     */
    private static function forMembers(): array
    {
        return ['etag' => '"r4f185399d15e262846057410bb924e57"', ...self::openNight(true), 'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]]];
    }

    public function test_the_events_page_draws_the_picture_under_its_title_with_its_open_graph_tags(): void
    {
        $this->api->answer('GET', '/api/v1/events/'.A::id('openNight'), 200, self::openNight(true));

        $response = $this->get('/events/'.A::id('openNight'))->assertOk();

        $html = (string) $response->getContent();
        $this->assertMatchesRegularExpression('#id="eventPanelTitle">Open night</h1>.*<img class="mh-event-picture mh-event-page__picture" src="'.preg_quote(self::address(), '#').'" width="640" height="360" alt="" data-testid="eventPicture">#s', $html);
        $head = (string) strstr($html, '</head>', true);
        $this->assertStringContainsString('<meta property="og:title" content="Open night">', $head);
        $this->assertStringContainsString('<meta property="og:type" content="website">', $head);
        $this->assertStringContainsString('<meta property="og:url" content="http://localhost/events/'.A::id('openNight').'">', $head);
        $this->assertStringContainsString('<meta property="og:image" content="http://localhost'.self::address().'">', $head);
        $this->assertStringContainsString('<meta property="og:image:width" content="640">', $head);
        $this->assertStringContainsString('<meta property="og:image:height" content="360">', $head);
    }

    public function test_an_event_with_no_picture_and_an_event_answered_short_draw_none_and_no_og_image(): void
    {
        $this->api->answer('GET', '/api/v1/events/'.A::id('openNight'), 200, self::openNight(false));
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $this->api->answer('GET', '/api/v1/events/'.A::id('members'), 200, [
            'id' => A::id('members'),
            'etag' => '"rc37b0703050106ea07c80b55affac81e"', 'title' => 'Members night',
            'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'meetings' => [['id' => A::id('meeting'), 'etag' => '"r7f80c1291bb206a6b2958258800607a2"', 'startsAt' => $starts->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $starts->modify('+2 hours')->format('Y-m-d\TH:i:s\Z'), 'day' => $starts->format('Y-m-d')]],
            'whole' => false, 'forWhom' => 'This is for members.',
        ]);
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([]));

        foreach (['openNight' => 'Open night', 'members' => 'Members night'] as $word => $title) {
            $response = $this->get('/events/'.A::id($word))->assertOk();
            $response->assertSee('<meta property="og:title" content="'.$title.'">', false)->assertDontSee('og:image', false)->assertDontSee('data-testid="eventPicture"', false);
        }
    }

    public function test_a_members_page_of_an_event_for_members_draws_its_picture_by_their_session_and_no_og_image(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/events/'.A::id('openNight'), 200, self::forMembers());

        $response = $this->get('/events/'.A::id('openNight'))->assertOk();

        $response->assertSee('<img class="mh-event-picture mh-event-page__picture" src="'.self::sessionAddress().'" width="640" height="360" alt="" data-testid="eventPicture">', false);
        $response->assertDontSee('og:image', false)->assertDontSee('src="'.self::address().'"', false);
    }

    public function test_an_event_open_to_everyone_draws_its_picture_for_a_visitor_and_for_a_member_each_from_their_address(): void
    {
        $this->api->answer('GET', '/api/v1/events/'.A::id('openNight'), 200, self::openNight(true));
        $this->api->answer('GET', '/api/v1/events/'.A::id('openNight'), 200, self::openNight(true));

        $visitor = $this->get('/events/'.A::id('openNight'))->assertOk();
        $this->signInAsMember();
        $member = $this->get('/events/'.A::id('openNight'))->assertOk();

        $visitor->assertSee('src="'.self::address().'" width="640"', false);
        $member->assertSee('src="'.self::sessionAddress().'" width="640"', false);
        foreach ([$visitor, $member] as $page) {
            $page->assertSee('<meta property="og:image" content="http://localhost'.self::address().'">', false);
        }
    }

    public function test_the_calendars_list_draws_each_events_picture_small_and_the_week_and_the_month_draw_none(): void
    {
        $this->api->fallback('GET', '/api/v1/eventCategories', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events', 200, A::list([self::openNight(true), C::dropIn('meetup', 'Meetup one', (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+4 days')->setTime(19, 0))]));

        $list = (string) $this->get('/?view=list')->assertOk()->getContent();
        $this->asANewRequest();
        $week = (string) $this->get('/?view=week')->assertOk()->getContent();
        $this->asANewRequest();
        $month = (string) $this->get('/?view=month')->assertOk()->getContent();

        $this->assertSame(1, substr_count($list, 'data-testid="calendarEventPicture"'), 'The event with a picture has it, and the one without has none.');
        $this->assertStringContainsString('<img class="mh-event__picture" src="'.self::address().'" width="640" height="360" alt="" loading="lazy" data-testid="calendarEventPicture">', $list);
        $this->assertStringContainsString('mh-event mh-event--picture', $list);
        $this->assertStringNotContainsString('calendarEventPicture', $week.$month);
    }

    public function test_a_members_calendar_draws_the_picture_of_an_event_for_members_by_their_session(): void
    {
        $this->signInAsMember();
        $this->api->fallback('GET', '/api/v1/eventCategories', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events', 200, A::list([self::forMembers()]));

        $list = (string) $this->get('/portal?view=list')->assertOk()->getContent();

        $this->assertStringContainsString('<img class="mh-event__picture" src="'.self::sessionAddress().'"', $list);
    }
}
