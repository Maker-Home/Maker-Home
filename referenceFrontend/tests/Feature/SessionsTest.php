<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * The home covers classes and events: `/sessions`, the old address of the calendar's own page, leads a
 * visitor to the visitor's home and a person signed in to the member's home, keeping what the address
 * asked of the calendar and nothing else of it; neither menu offers a page of classes and events. Each
 * view of the home's calendar asks the server for its own span of days, and a line of it opens the session's
 * own page, naming the calendar's list and month, the parts the panel redraws when it closes after a
 * press in it. What the calendar draws of each session is held by CalendarPagesTest.
 */
final class SessionsTest extends PortalTestCase
{
    public function test_the_old_address_leads_a_visitor_home_with_what_it_asked_of_the_calendar(): void
    {
        $this->get('/sessions')->assertRedirect('http://localhost/');
        $this->get('/sessions?view=week&show=free&month=2&other=x')->assertStatus(302)->assertRedirect('http://localhost/?view=week&show=free');
        $this->assertSame([], $this->api->calls, 'Nothing is asked of the server to lead the way.');
    }

    public function test_the_old_address_leads_a_person_signed_in_to_the_members_home(): void
    {
        $this->signInAsMember();

        $this->get('/sessions?view=month')->assertStatus(302)->assertRedirect('http://localhost/portal?view=month');
    }

    public function test_neither_menu_offers_a_page_of_classes_and_events(): void
    {
        $visitor = (string) $this->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost"\s+aria-current="page"\s*><span class="nav-link-title">Home</span></a>#', $visitor);
        $this->assertStringNotContainsString('<span class="nav-link-title">Classes and events</span>', $visitor);

        $this->signInAsMember();
        $member = (string) $this->get('/portal')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/portal"\s+aria-current="page"\s*>\s*<span class="nav-link-title">Home</span>#', $member);
        $this->assertStringNotContainsString('<span class="nav-link-title">Classes and events</span>', $member);
        $this->assertStringNotContainsString('href="http://localhost/sessions"', $member);
    }

    public function test_each_view_of_the_homes_calendar_is_a_link_and_asks_the_server_for_its_own_days(): void
    {
        $today = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $list = (string) $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/?view=month"', $list);
        $this->assertStringContainsString('href="http://localhost/?view=week"', $list);
        $listed = $this->api->callsTo('GET', '/api/v1/sessions')[0]['query'];
        $this->assertSame($today->format('Y-m-d'), $listed['from'], 'The list runs from today.');
        foreach (['month' => [$today->format('Y-m-01'), $today->format('Y-m-t')], 'week' => null] as $view => $span) {
            $this->asANewRequest();
            $response = $this->get('/?view='.$view);

            $response->assertOk();
            $response->assertSee('mh-calendar--'.$view, false);
            $response->assertSee('Nothing is on the calendar yet.');
            $asked = $this->api->callsTo('GET', '/api/v1/sessions');
            $query = $asked[count($asked) - 1]['query'];
            if ($span !== null) {
                $this->assertSame($span, [$query['from'], $query['until']]);
            } else {
                $this->assertSame(6, (int) (new \DateTimeImmutable($query['from']))->diff(new \DateTimeImmutable($query['until']))->days);
            }
        }
    }

    public function test_a_line_of_the_calendar_opens_the_events_own_page_as_a_page_of_its_own(): void
    {
        $opened = C::session('opened', 'A sample class', new \DateTimeImmutable('+1 day 18:00', new \DateTimeZone('UTC')));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([$opened]));

        $response = $this->get('/');

        $response->assertSee('<a class="mh-session" href="'.$this->sessionAddress($opened).'" data-mh-page>', false);
        $response->assertDontSee('data-mh-modal>', false);
    }

    public function test_in_the_month_view_each_line_of_the_big_month_opens_its_event_as_a_page_and_no_small_month_is_drawn(): void
    {
        $this->signInAsMember();
        $starts = new \DateTimeImmutable('+1 day 18:00', new \DateTimeZone('UTC'));
        $mine = C::session('mine', 'A class of theirs', $starts);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([$mine]));

        $html = (string) $this->get('/portal?view=month')->assertOk()->getContent();

        $this->assertStringContainsString('<a class="mh-month__event" href="'.$this->sessionAddress($mine).'" data-mh-page>A class of theirs</a>', $html);
        $this->assertStringNotContainsString('mh-calendar__month', $html);
    }
}
