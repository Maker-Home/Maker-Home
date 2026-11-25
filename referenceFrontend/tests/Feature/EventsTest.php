<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Calendar\CalendarShown;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;

/**
 * The home covers classes and events: `/events`, the old address of the calendar's own page, leads a
 * visitor to the visitor's home and a person signed in to the member's home, keeping what the address
 * asked of the calendar and nothing else of it; neither menu offers a page of classes and events. Each
 * view of the home's calendar asks the server for its own span of days, and a line of it opens the event's
 * own page, naming the calendar's list and month, the parts the panel redraws when it closes after a
 * press in it. What the calendar draws of each event is held by CalendarPagesTest.
 */
final class EventsTest extends PortalTestCase
{
    public function test_the_old_address_leads_a_visitor_home_with_what_it_asked_of_the_calendar(): void
    {
        $this->get('/events')->assertRedirect('http://localhost/');
        $this->get('/events?view=week&show=free&month=2&other=x')->assertStatus(302)->assertRedirect('http://localhost/?view=week&show=free');
        $this->assertSame([], $this->api->calls, 'Nothing is asked of the server to lead the way.');
    }

    public function test_the_old_address_leads_a_person_signed_in_to_the_members_home(): void
    {
        $this->signInAsMember();

        $this->get('/events?view=month')->assertStatus(302)->assertRedirect('http://localhost/portal?view=month');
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
        $this->assertStringNotContainsString('href="http://localhost/events"', $member);
    }

    public function test_each_view_of_the_homes_calendar_is_a_link_and_asks_the_server_for_its_own_days(): void
    {
        $today = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $list = (string) $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/?view=month"', $list);
        $this->assertStringContainsString('href="http://localhost/?view=week"', $list);
        $listed = $this->api->callsTo('GET', '/api/v1/events')[0]['query'];
        $this->assertSame($today->format('Y-m-d'), $listed['from'], 'The list runs from today.');
        foreach (['month' => [$today->format('Y-m-01'), $today->format('Y-m-t')], 'week' => null] as $view => $span) {
            $this->asANewRequest();
            $response = $this->get('/?view='.$view);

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

    public function test_a_line_of_the_calendar_opens_the_events_own_page_in_the_modal(): void
    {
        $this->api->answer('GET', '/api/v1/events', 200, A::list([C::event('opened', 'A sample class', new \DateTimeImmutable('+1 day 18:00', new \DateTimeZone('UTC')))]));

        $response = $this->get('/');

        $response->assertSee('<a class="mh-event" href="http://localhost/events/'.A::id('opened').'" data-mh-target="calendarLines calendarDays" data-mh-modal>', false);
    }

    public function test_the_calendars_list_and_month_are_parts_drawn_again_from_the_page_and_the_month_is_always_there(): void
    {
        $this->signInAsMember();
        $starts = new \DateTimeImmutable('+1 day 18:00', new \DateTimeZone('UTC'));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([C::event('mine', 'A class of theirs', $starts, ['priceFor' => 'member', 'yours' => ['registration' => C::yoursRegistration(A::id('registration')), 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false]])]));

        $parts = InPlace::parts((string) $this->get('/portal', InPlace::read(CalendarShown::PARTS))->assertOk()->getContent(), CalendarShown::PARTS);

        $this->assertMatchesRegularExpression('#data-mh-target="'.CalendarShown::PARTS.'" data-mh-modal="">.*You are registered</span>.*A class of theirs#s', $parts[CalendarShown::MAIN], 'The mark a press in the panel changes is in the list it redraws.');
        $this->assertStringContainsString('mh-month__day--on', $parts[CalendarShown::MONTH]);

        $this->asANewRequest();
        $month = InPlace::part((string) $this->get('/portal?view=month')->assertOk()->getContent(), CalendarShown::MONTH);
        $this->assertStringContainsString('hidden', explode('>', $month)[0], 'In the Month view the small month is drawn hidden, so it can be drawn again.');
        $this->assertStringNotContainsString('mh-month__day', $month);
    }
}
