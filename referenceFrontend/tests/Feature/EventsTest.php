<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The calendar page, `/events`: for a visitor in the public layout under the organization's name, with a
 * sign-in that comes back to it; for a person signed in in the member's layout, with the chips only a
 * member has and its entry in the member's menu marked. No operation answers events yet, so it shows
 * nothing on the calendar, in each of its three views; a visitor's page may be kept.
 */
final class EventsTest extends PortalTestCase
{
    public function test_a_visitor_sees_the_empty_calendar_under_the_organizations_name_and_a_sign_in_that_comes_back(): void
    {
        $response = $this->get('/events');

        $response->assertOk();
        $response->assertSee('<title>Classes and events · '.A::organization('UTC')['name'].'</title>', false);
        $response->assertSee('data-testid="publicNavigation"', false);
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/events"\s+aria-current="page"\s*>\s*<span class="nav-link-title">Classes and events</span>#', (string) $response->getContent());
        $response->assertSee('<h1 class="page-title">Classes and events</h1>', false);
        $response->assertSee('Nothing is on the calendar yet.');
        $response->assertSee('href="http://localhost/signIn?returnTo=%2Fevents"', false);
        $response->assertDontSee('>Mine</a>', false);
        $response->assertDontSee('data-testid="portalNavigation"', false);
        $this->assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_calendar_offers_its_three_views_as_links_and_each_is_drawn_with_nothing_on_it(): void
    {
        $list = (string) $this->get('/events')->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/events?view=month"', $list);
        $this->assertStringContainsString('href="http://localhost/events?view=week"', $list);
        foreach (['month', 'week'] as $view) {
            $response = $this->get('/events?view='.$view);

            $response->assertOk();
            $response->assertSee('mh-calendar--'.$view, false);
            $response->assertSee('Nothing is on the calendar yet.');
        }
    }

    public function test_a_signed_in_member_sees_it_in_the_members_layout_with_the_members_chips_and_its_entry_marked(): void
    {
        $this->signInAsMember();

        $response = $this->get('/events');

        self::assertPortalPage($response);
        $response->assertDontSee('data-testid="publicNavigation"', false);
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/events"\s+aria-current="page"\s*>\s*<span class="nav-link-title">Classes and events</span>#', (string) $response->getContent());
        $response->assertSee('>Mine</a>', false);
        $response->assertSee('Nothing is on the calendar yet.');
        $response->assertDontSee('returnTo', false);
    }

    public function test_the_members_menu_offers_the_calendar_on_their_home(): void
    {
        $this->signInAsMember();

        $response = $this->get('/portal');

        $response->assertOk();
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/events"\s*>\s*<span class="nav-link-title">Classes and events</span>#', (string) $response->getContent());
    }
}
