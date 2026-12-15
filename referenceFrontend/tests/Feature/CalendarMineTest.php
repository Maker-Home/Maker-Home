<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Calendar\CalendarLines;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * The calendar for a member signed in (docs/design.md EVT-2, EVT-3, POR-8): a line's button reads
 * "Register" where the server says they may register and "Details" otherwise, a line they are registered
 * for carries "You are registered", and the chip Mine asks the server for their own; a visitor's calendar
 * has no chip Mine, and an address that names it is read without it.
 */
final class CalendarMineTest extends PortalTestCase
{
    public function test_a_member_sees_register_where_the_server_says_they_may_and_the_mark_where_they_are_registered(): void
    {
        $this->signInAsMember();
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+2 days')->setTime(18, 0);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([
            C::session('open', 'An open class', $starts, ['priceFor' => 'member', 'yours' => ['registration' => null, 'mayRegister' => true, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false]]),
            C::session('held', 'A class of theirs', $starts->modify('+1 hour'), ['priceFor' => 'member', 'yours' => ['registration' => C::yoursRegistration(A::id('registration')), 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false]]),
            C::session('full', 'A full class', $starts->modify('+2 hours'), ['priceFor' => 'member', 'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => ['code' => 'sessionFull', 'words' => 'This session is full.'], 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false]]),
        ]));

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#An open class.*?<span class="btn btn-sm btn-primary">'.CalendarLines::REGISTER.'</span>#s', $html);
        $this->assertMatchesRegularExpression('#mh-session--mine.*?You are registered</span>\s*</span>\s*<span class="mh-session__title">A class of theirs#s', $html);
        $this->assertMatchesRegularExpression('#A full class.*?<span class="btn btn-sm btn-outline-secondary">Details</span>#s', $html);
        $this->assertSame(1, substr_count($html, 'You are registered'));
    }

    public function test_the_chip_mine_asks_the_server_for_the_members_own(): void
    {
        $this->signInAsMember();

        $html = (string) $this->get('/portal')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a class="mh-chip" href="http://localhost/portal\\?show=mine" data-mh-target="calendarWhole"\\s*>Mine</a>#', $html);
        $this->assertArrayNotHasKey('mine', $this->api->callsTo('GET', '/api/v1/sessions')[0]['query']);

        $this->asANewRequest();
        $mine = (string) $this->get('/portal?show=mine')->assertOk()->getContent();
        $calls = $this->api->callsTo('GET', '/api/v1/sessions');
        $this->assertSame('true', $calls[count($calls) - 1]['query']['mine']);
        $this->assertMatchesRegularExpression('#href="http://localhost/portal" data-mh-target="calendarWhole"\\s+aria-current="true"\\s*>Mine</a>#', $mine, 'The chip is on, and pressing it again shows everything.');
    }

    public function test_a_visitor_has_no_chip_mine_and_an_address_naming_it_is_read_without_it(): void
    {
        $html = (string) $this->get('/?show=mine')->assertOk()->getContent();

        $this->assertStringNotContainsString('>Mine</a>', $html);
        $this->assertArrayNotHasKey('mine', $this->api->callsTo('GET', '/api/v1/sessions')[0]['query']);
        $this->assertStringContainsString('Nothing is on the calendar yet.', $html, 'Nothing is filtered: the calendar is the visitor\'s whole calendar.');
    }
}
