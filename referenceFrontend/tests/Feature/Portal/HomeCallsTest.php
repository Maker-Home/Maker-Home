<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\ApiClient\PermissionKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * The calls the member's home makes (App\Http\Controllers\Portal\Home\ShowHome), exactly, for four people:
 * a plain member, an instructor, an admin whose role's powers are live and an admin whose are not. The read
 * of who is calling goes first, alone; then two rounds sent together, the first with the payment
 * problem's cases the shell asks for every page of the portal, the second asking what needs the first's
 * answers; then what is read in turn as the page is drawn. The card Yours asks for the person's own
 * list in the second round, beside the calendar's, for every person, and the Admin card asks for no task list
 * where the server could only answer that the second factor is needed. The calendar's list draws the
 * times areas are taken by private sessions, as its month and week do (EVT-26), so the second round asks
 * listAreaBusyTimes beside the sessions it draws them among. A change that adds a call to the home, or
 * moves one between rounds, fails here.
 */
final class HomeCallsTest extends PortalTestCase
{
    /**
     * The four people, and for each the calls of the two rounds sent together, by their operations, and
     * every call the home makes, in order: each by its method, its path and the names of its query's
     * fields.
     *
     * @return array<string, array{0: string, 1: list<list<string>>, 2: list<string>}>
     */
    public static function people(): array
    {
        $first = ['readOrganization', 'listPersonRecoveryCases', 'listAnnouncements', 'listCategories', 'readPerson'];
        $second = ['listSessions', 'listAreaBusyTimes', 'listSessions'];
        $firstCalls = [
            'GET /api/v1/tokens/current include',
            'GET /api/v1/organization',
            'GET /api/v1/people/'.A::id('signedIn').'/recoveryCases limit,status',
            'GET /api/v1/announcements limit,status',
            'GET /api/v1/categories limit',
            'GET /api/v1/people/'.A::id('signedIn').' include',
            'GET /api/v1/sessions coming,from,limit,until',
            'GET /api/v1/areaBusyTimes from,limit,until',
            'GET /api/v1/sessions coming,from,limit,mine,until',
        ];

        return [
            'a plain member' => ['member', [$first, $second], $firstCalls],
            'an instructor' => ['instructor', [$first, [...$second, 'listSessions']], [...$firstCalls, 'GET /api/v1/sessions from,instructorId,limit,until']],
            'an admin whose powers are live' => ['adminLive', [$first, $second], $firstCalls],
            'an admin whose powers are not live' => ['adminLapsed', [$first, $second], $firstCalls],
        ];
    }

    /**
     * @param  string  $who  Who is signed in.
     * @param  list<list<string>>  $rounds  The calls of each round sent together, by their operations.
     * @param  list<string>  $calls  Every call the home makes for them, in order.
     */
    #[DataProvider('people')]
    public function test_the_home_makes_these_calls_and_no_others(string $who, array $rounds, array $calls): void
    {
        $this->signInAs($who);

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertSame($calls, $this->made());
        $this->assertSame($rounds, $this->api->sentTogether);
        $this->assertStringContainsString('data-testid="yoursCard"', $html);
        $this->assertStringContainsString('Coming class', $html);
        $this->assertStringContainsString('Paid class', $html);
    }

    public function test_in_the_month_the_card_yours_asks_for_its_own_with_the_calendar_and_the_busy_times(): void
    {
        $this->signInAs('member');
        $this->api->respond('GET', '/api/v1/areaBusyTimes', 200, A::list([]));

        $html = (string) $this->get('/portal?view=month')->assertOk()->getContent();

        $this->assertSame(['listSessions', 'listAreaBusyTimes', 'listSessions'], $this->api->sentTogether[1]);
        $this->assertCount(2, $this->api->sentTogether);
        $this->assertStringContainsString('data-testid="yoursCard"', $html);
    }

    public function test_a_call_of_the_second_round_refused_costs_only_its_own_card(): void
    {
        $this->signInAs('adminLive', calendarRefused: true);

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertSame(['listSessions', 'listAreaBusyTimes', 'listSessions'], $this->api->sentTogether[1]);
        $this->assertStringContainsString('The calendar could not be read just now.', $html);
        $this->assertStringContainsString('data-testid="yoursCard"', $html);
        $this->assertStringContainsString('Coming class', $html);
    }

    public function test_a_second_request_asks_afresh_once_what_the_first_kept_is_forgotten(): void
    {
        $this->signInAs('member');
        $this->get('/portal')->assertOk();
        $this->drawAfresh();
        $this->api->sentTogether = [];
        $this->signInAs('member');

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertSame([['readOrganization', 'listPersonRecoveryCases', 'listAnnouncements', 'listCategories', 'readPerson'], ['listSessions', 'listAreaBusyTimes', 'listSessions']], $this->api->sentTogether);
        $this->assertStringContainsString('Coming class', $html);
    }

    public function test_for_a_member_registered_for_nothing_the_card_yours_asks_in_the_second_round_and_nothing_alone_after(): void
    {
        $this->signInAs('member', registered: false);

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertSame(['listSessions', 'listAreaBusyTimes', 'listSessions'], $this->api->sentTogether[1]);
        $this->assertCount(2, $this->api->sentTogether);
        $this->assertCount(1, array_filter($this->api->callsTo('GET', '/api/v1/sessions'), static fn (array $call): bool => ($call['query']['mine'] ?? null) === 'true'));
        $this->assertCount(9, $this->api->calls, 'The token, five reads, then three: none read alone after them.');
        $this->assertStringNotContainsString('data-testid="yoursCard"', $html);
    }

    /**
     * Sign in one of the four people, with a calendar that holds two sessions they are registered for and,
     * for the instructor, a class they teach today.
     *
     * @param  string  $who  `member`, `instructor`, `adminLive` or `adminLapsed`.
     * @param  bool  $registered  Whether the person is registered for the two sessions, which the calendar
     *                            and their own list then hold.
     * @param  bool  $limited  For an admin, whether their one role is held within a limit.
     * @param  bool  $calendarRefused  Whether the calendar's read is refused, the person's own list then
     *                                 answering the two sessions.
     */
    private function signInAs(string $who, bool $registered = true, bool $limited = false, bool $calendarRefused = false): void
    {
        $admin = $who === 'adminLive' || $who === 'adminLapsed';
        $role = A::roleGrant('holding', 'signedIn', 'Sample Member', 'staffRole', 'Sample role');
        if ($limited) {
            $role['limit'] = ['type' => 'area', 'recordId' => A::id('area')];
        }
        $this->signInAsMember(
            ['roles' => $admin ? [$role] : []],
            [self::membershipResponse('good')],
            $admin ? [PermissionKey::MembersPersonView->value] : [],
            ['member' => true, 'teaching' => $who === 'instructor', 'rolePowersLive' => $who !== 'adminLapsed'],
        );
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $yours = static fn (string $word, string $state): array => ['registration' => C::yoursRegistration(A::id($word), state: $state), 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false];
        $sessions = [
            C::session('comingEvent', 'Coming class', $starts, ['priceFor' => 'member', 'yours' => $yours('coming', 'confirmed')]),
            C::session('paidEvent', 'Paid class', $starts->modify('+1 day'), ['priceFor' => 'member', 'yours' => $yours('paid', 'awaitingPayment')]),
        ];
        if ($who === 'instructor') {
            $sessions[] = C::session('taughtEvent', 'Taught class', (new \DateTimeImmutable('today 23:00', new \DateTimeZone('UTC'))), [
                'priceFor' => 'member',
                'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true],
                'instructors' => [['id' => A::id('signedIn'), 'etag' => '"r0ad600f284e24ff14fdd05e69b2a7859"', 'name' => 'Sample Member', 'photoUrl' => null]],
            ]);
        }
        if ($calendarRefused) {
            $this->api->respond('GET', '/api/v1/sessions', 503, A::refusal('unavailable', 'The calendar could not be read just now.'));
        } else {
            $this->api->respond('GET', '/api/v1/sessions', 200, A::list($registered ? $sessions : []));
        }
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list($registered ? $sessions : []));
    }

    /**
     * Every call made, in order, each by its method, its path and the names of its query's fields.
     *
     * @return list<string>
     */
    private function made(): array
    {
        return array_map(static function (array $call): string {
            $fields = array_keys($call['query']);
            sort($fields);

            return trim($call['method'].' '.$call['path'].' '.implode(',', $fields));
        }, $this->api->calls);
    }
}
