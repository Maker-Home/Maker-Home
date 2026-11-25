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
 * of who is calling goes first, alone; then two rounds sent together, the second asking what needs the
 * first's answers; then what is read in turn as the page is drawn. The card Yours takes the person's next
 * two from the calendar's own answer where that answer holds them, and the Admin card asks for no queue
 * where the server could only answer that the second factor is needed. A change that adds a call to the
 * home, or moves one between rounds, fails here.
 */
final class HomeCallsTest extends PortalTestCase
{
    /** The server's words for a role whose powers are not live in this session. */
    private const string LAPSED = 'Verify with your second factor to use this role, or set one up on the security page if you have none.';

    /**
     * The four people, and for each the calls of the two rounds sent together, by their operations, and
     * every call the home makes, in order: each by its method, its path and the names of its query's
     * fields. The second factor's step of the admin whose powers are not live is what draws the dialog
     * that asks for it over the Admin card, a write, sent in turn after the rounds.
     *
     * @return array<string, array{0: string, 1: list<list<string>>, 2: list<string>}>
     */
    public static function people(): array
    {
        $first = ['readOrganization', 'listAnnouncements', 'listEventCategories', 'readPerson'];
        $firstCalls = [
            'GET /api/v1/tokens/current',
            'GET /api/v1/organization',
            'GET /api/v1/announcements limit,status',
            'GET /api/v1/eventCategories limit',
            'GET /api/v1/people/'.A::id('signedIn').' include',
            'GET /api/v1/events coming,from,limit,until',
            'GET /api/v1/people/'.A::id('signedIn').'/recoveryCases limit,standing',
        ];

        return [
            'a plain member' => ['member', [$first, ['listEvents', 'listPersonRecoveryCases']], $firstCalls],
            'an instructor' => ['instructor', [$first, ['listEvents', 'listPersonRecoveryCases', 'listEvents']], [...$firstCalls, 'GET /api/v1/events from,instructorId,limit,until']],
            'an admin whose powers are live' => ['adminLive', [$first, ['listEvents', 'listPersonRecoveryCases', 'listQueues']], [...$firstCalls, 'GET /api/v1/queues limit']],
            'an admin whose powers are not live' => ['adminLapsed', [$first, ['listEvents', 'listPersonRecoveryCases']], [...$firstCalls, 'POST /api/v1/frontendReauthentications/secondFactorAgainSteps']],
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
        $this->api->answer('GET', '/api/v1/areaBusyTimes', 200, A::list([]));

        $html = (string) $this->get('/portal?view=month')->assertOk()->getContent();

        $this->assertSame(['listEvents', 'listAreaBusyTimes', 'listPersonRecoveryCases', 'listEvents'], $this->api->sentTogether[1]);
        $this->assertCount(2, $this->api->sentTogether);
        $this->assertStringContainsString('data-testid="yoursCard"', $html);
    }

    public function test_a_call_of_the_second_round_refused_costs_only_its_own_card(): void
    {
        $this->signInAs('adminLive', calendarRefused: true);

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertSame(['listEvents', 'listPersonRecoveryCases', 'listQueues'], $this->api->sentTogether[1]);
        $this->assertStringContainsString('The calendar could not be read just now.', $html);
        $this->assertStringContainsString('Nothing needs attention', $html);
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

        $this->assertSame([['readOrganization', 'listAnnouncements', 'listEventCategories', 'readPerson'], ['listEvents', 'listPersonRecoveryCases']], $this->api->sentTogether);
        $this->assertStringContainsString('Coming class', $html);
    }

    public function test_the_card_yours_still_asks_for_the_persons_own_when_the_calendar_holds_fewer_than_two(): void
    {
        $this->signInAs('member', ownInCalendar: false);

        $this->get('/portal')->assertOk();

        $this->assertCount(1, array_filter($this->api->callsTo('GET', '/api/v1/events'), static fn (array $call): bool => ($call['query']['mine'] ?? null) === 'true'));
    }

    public function test_an_admin_whose_powers_are_not_live_is_asked_for_the_second_factor_in_the_admin_card_with_no_call(): void
    {
        $this->signInAs('adminLapsed');

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/queues'));
        $card = substr($html, (int) strpos($html, 'data-testid="adminCard"'));
        $this->assertStringContainsString('data-code="secondFactorNeeded"', substr($card, 0, (int) strpos($card, '</section>')));
        $this->assertStringContainsString(self::LAPSED, $card);
    }

    public function test_an_admin_whose_only_role_is_limited_is_still_asked_about_the_queues(): void
    {
        $this->signInAs('adminLapsed', limited: true);

        $this->get('/portal')->assertOk();

        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/queues'));
    }

    /**
     * Sign in one of the four people, with a calendar that holds two events they are registered for and,
     * for the instructor, a class they teach today.
     *
     * @param  string  $who  `member`, `instructor`, `adminLive` or `adminLapsed`.
     * @param  bool  $ownInCalendar  Whether the calendar holds the events the person is registered for.
     * @param  bool  $limited  For an admin, whether their one role is held within a limit.
     * @param  bool  $calendarRefused  Whether the calendar's read is refused, the person's own list then
     *                                 answering the two events.
     */
    private function signInAs(string $who, bool $ownInCalendar = true, bool $limited = false, bool $calendarRefused = false): void
    {
        $admin = $who === 'adminLive' || $who === 'adminLapsed';
        $role = A::givenRole('holding', 'signedIn', 'Sample Member', 'staffRole', 'Sample role');
        if ($limited) {
            $role['limit'] = ['type' => 'area', 'recordId' => A::id('area')];
        }
        $this->signInAsMember(
            ['roles' => $admin ? [$role] : []],
            [self::membershipAnswer('good')],
            $admin ? [PermissionKey::MembersPersonView->value] : [],
            ['member' => true, 'teaching' => $who === 'instructor', 'rolePowersLive' => $who !== 'adminLapsed'],
        );
        $this->api->fallback('GET', '/api/v1/queues', 200, A::list([]));
        if ($who === 'adminLapsed') {
            $this->api->answer('GET', '/api/v1/queues', 403, A::refusal('secondFactorNeeded', self::LAPSED));
            $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());
        }
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $yours = static fn (string $word, string $state): array => ['registration' => C::yoursRegistration(A::id($word), state: $state), 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false];
        $events = [
            C::event('comingEvent', 'Coming class', $starts, ['priceFor' => 'member', 'yours' => $yours('coming', 'confirmed')]),
            C::event('paidEvent', 'Paid class', $starts->modify('+1 day'), ['priceFor' => 'member', 'yours' => $yours('paid', 'awaitingPayment')]),
        ];
        if ($who === 'instructor') {
            $events[] = C::event('taughtEvent', 'Taught class', (new \DateTimeImmutable('today 23:00', new \DateTimeZone('UTC'))), [
                'priceFor' => 'member',
                'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true],
                'instructors' => [['id' => A::id('signedIn'), 'etag' => '"r0ad600f284e24ff14fdd05e69b2a7859"', 'name' => 'Sample Member', 'hasPhoto' => false]],
            ]);
        }
        if ($calendarRefused) {
            $this->api->answer('GET', '/api/v1/events', 503, A::refusal('unavailable', 'The calendar could not be read just now.'));
            $this->api->answer('GET', '/api/v1/events', 200, A::list($events));
        } elseif ($ownInCalendar) {
            $this->api->answer('GET', '/api/v1/events', 200, A::list($events));
        } else {
            $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
            $this->api->answer('GET', '/api/v1/events', 200, A::list($events));
        }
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
