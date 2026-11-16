<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * The calendar page, `/events`: for a visitor in the public layout under the organization's name and the
 * headline block, with a sign-in that comes back to it and the card that leads members in; for a person
 * signed in in the member's layout, with the same headline block and its entry in the member's menu
 * marked. Each of its three views asks the server for its own span of days, a visitor's page may be kept a
 * minute, and a signed-in page is not stored. What the calendar draws of each event is held by
 * CalendarPagesTest.
 */
final class EventsTest extends PortalTestCase
{
    public function test_a_visitor_sees_the_headline_block_the_calendar_and_a_sign_in_that_comes_back(): void
    {
        $response = $this->get('/events');

        $response->assertOk();
        $response->assertSee('<title>Classes and events · '.A::organization('UTC')['name'].'</title>', false);
        $response->assertSee('data-testid="publicNavigation"', false);
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/events"\s+aria-current="page"\s*>\s*<span class="nav-link-title">Classes and events</span>#', (string) $response->getContent());
        $response->assertSeeInOrder(['Classes and events', A::organization('UTC')['name'], 'Classes and events, and the way in for members.', 'Coming up']);
        $response->assertSee('<h1 class="mh-hero__title" id="heroTitle">'.A::organization('UTC')['name'].'</h1>', false);
        $response->assertSee('Nothing is on the calendar yet.');
        $response->assertSee('href="http://localhost/signIn?returnTo=%2Fevents"', false);
        $response->assertSee('Members pay less');
        $response->assertDontSee('>Mine</a>', false);
        $response->assertDontSee('data-testid="portalNavigation"', false);
        $this->assertSame('max-age=60, private', $response->headers->get('Cache-Control'));
    }

    public function test_the_organizations_own_words_are_the_headline_block(): void
    {
        $this->api->answer('GET', '/api/v1/organization', 200, ['headline' => 'A sample headline.', 'introduction' => 'A sample line under it.', 'notSet' => []] + A::organization('UTC'));

        $response = $this->get('/events');

        $response->assertSee('<h1 class="mh-hero__title" id="heroTitle">A sample headline.</h1>', false);
        $response->assertSee('<p class="mh-hero__sub">A sample line under it.</p>', false);
        $response->assertDontSee('Classes and events, and the way in for members.');
    }

    public function test_each_view_is_a_link_and_asks_the_server_for_its_own_days(): void
    {
        $today = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $list = (string) $this->get('/events')->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/events?view=month"', $list);
        $this->assertStringContainsString('href="http://localhost/events?view=week"', $list);
        $listed = $this->api->callsTo('GET', '/api/v1/events')[0]['query'];
        $this->assertSame($today->format('Y-m-d'), $listed['from'], 'The list runs from today.');
        foreach (['month' => [$today->format('Y-m-01'), $today->format('Y-m-t')], 'week' => null] as $view => $span) {
            $response = $this->get('/events?view='.$view);

            $response->assertOk();
            $response->assertSee('mh-calendar--'.$view, false);
            $response->assertSee('Nothing is on the calendar yet.');
            $asked = $this->api->callsTo('GET', '/api/v1/events');
            $query = $asked[count($asked) - 1]['query'];
            if ($span !== null) {
                $this->assertSame($span, [$query['from'], $query['until']]);
            } else {
                $this->assertSame(6, (int) (new \DateTimeImmutable($query['from']))->diff(new \DateTimeImmutable($query['until']))->days);
            }
        }
    }

    public function test_a_signed_in_member_sees_it_in_the_members_layout_under_the_headline_block_and_it_is_not_stored(): void
    {
        $this->signInAsMember();

        $response = $this->get('/events');

        self::assertPortalPage($response);
        $response->assertDontSee('data-testid="publicNavigation"', false);
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/events"\s+aria-current="page"\s*>\s*<span class="nav-link-title">Classes and events</span>#', (string) $response->getContent());
        $response->assertSee('data-testid="welcome"', false);
        $response->assertSee('Nothing is on the calendar yet.');
        $response->assertSee('>Mine</a>', false);
        $response->assertDontSee('Ones I can take');
        $response->assertDontSee('Members pay less');
        $response->assertDontSee('returnTo', false);
    }

    public function test_the_members_menu_offers_the_calendar_on_their_home(): void
    {
        $this->signInAsMember();

        $response = $this->get('/portal');

        $response->assertOk();
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/events"\s*>\s*<span class="nav-link-title">Classes and events</span>#', (string) $response->getContent());
    }

    public function test_a_line_of_the_calendar_opens_the_events_own_page_in_the_modal(): void
    {
        $this->api->answer('GET', '/api/v1/events', 200, A::list([C::event('opened', 'A sample class', new \DateTimeImmutable('+1 day 18:00', new \DateTimeZone('UTC')))]));

        $response = $this->get('/events');

        $response->assertSee('<a class="mh-event" href="http://localhost/events/'.A::id('opened').'" data-mh-modal>', false);
    }
}
