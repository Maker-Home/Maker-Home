<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\RequestChange;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\RespondToModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;

/**
 * An instructor's request to move or cancel a class, on the member's side (docs/design.md EVT-11,
 * POR-12), with the client faked: Ask to move and Ask to cancel on the roster's card while no request
 * waits, and the notice with Withdraw while one does; Move and Cancel class where the change would be
 * made at once, even while a request waits; each form and what it sends; a double booking and Move anyway;
 * where each answer lands and what it says once; a refusal at its field; and the mark on Classes you teach.
 */
final class ChangeRequestsTest extends PortalTestCase
{
    /** The class every test opens. */
    private const string CLASS_WORD = 'woodClass';

    /** The request that waits, where one does. */
    private const string REQUEST_WORD = 'askedMove';

    /** Now, for every test: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->giveClassesReads();
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 404, A::refusal('notFound', 'This was not found.'));
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
    }

    /**
     * Sign an instructor in, whose read of who is calling says whether they may schedule a class, and so
     * whether the areas can be read for them.
     *
     * @param  bool  $schedules  Whether they may schedule a class.
     * @param  ?int  $lengthSeconds  How long a class of its program is, where it states one.
     */
    private function signInTeaching(bool $schedules = true, ?int $lengthSeconds = null): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'schedulesSessions' => $schedules] + A::currentToken($this->personId, $this->signInSessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/sessionScheduling', 200, [
            'etag' => '"rc60e249a364dcc90e9d02eb069ec61d6"',
            'programs' => [['id' => A::id('program'), 'etag' => '"rbb18ece5cb4c19ccbefc1e8fefff6774"', 'name' => 'Sample program', 'lengthSeconds' => $lengthSeconds]],
            'areas' => [['id' => A::id('area'), 'etag' => '"r785b68806ef49f750e8c1839ef77edb1"', 'name' => 'Area one'], ['id' => A::id('lab'), 'etag' => '"rff21b36a6875f899f9c4e91ebacffa69"', 'name' => 'Laser lab']],
        ]);
    }

    /**
     * The class: tomorrow evening, in Area one for the whole class (EVT-25), as the server answers it to
     * its instructor.
     *
     * @param  ?string  $pending  The type of a request that waits; null for none.
     * @param  bool  $atOnce  Whether a move or a cancel by the instructor would be made at once.
     * @return array<string, mixed>
     */
    private function taught(?string $pending = null, bool $atOnce = false): array
    {
        $session = C::session(self::CLASS_WORD, 'Woodshop basics', $this->now->addDay()->setTime(18, 0), [
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => $atOnce, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true],
            'instructors' => [['id' => A::id('signedIn'), 'etag' => '"rdca38957793b630deedc159ce6e52fed"', 'name' => 'Sample Member', 'photoUrl' => null]],
        ]);
        $session['areas'] = [['area' => $session['place']['area'], 'startsAt' => null, 'endsAt' => null]];

        return $pending === null ? $session : ['etag' => '"r1cc878822e854e957a3b0033ccab65a1"', ...$session, 'pendingChangeRequest' => ['id' => A::id(self::REQUEST_WORD), 'etag' => '"r3d9a2d6b43147bd8596e277cdd01a721"', 'type' => $pending]];
    }

    /**
     * A request as the server answers it.
     *
     * @param  string  $type  Move or cancel.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function request(string $type, array $fields = []): array
    {
        return [
            'id' => A::id(self::REQUEST_WORD),
            'etag' => '"r3d9a2d6b43147bd8596e277cdd01a721"', 'session' => ['id' => A::id(self::CLASS_WORD), 'etag' => '"rcf884c848f7460625c3cd6bccd942a93"', 'name' => 'Woodshop basics'], 'requestedBy' => A::personSummary('signedIn', 'Sample Member'),
            'type' => $type, 'reason' => 'The saw is out for repair.', 'state' => 'pending', 'automatic' => false, 'createdAt' => $this->now->subDays(2)->format(C::MOMENT), ...$fields,
        ];
    }

    /**
     * Script the class's card: the class, with nobody registered.
     *
     * @param  array<string, mixed>  $session  The class.
     */
    private function scriptCard(array $session): void
    {
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $session);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/registrations', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkIns', 200, A::list([]));
    }

    /**
     * The address of the class's card, or of a page under it.
     *
     * @param  string  $under  The path under the card; empty for the card.
     */
    private static function card(string $under = ''): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).$under;
    }

    /**
     * What Ask to move sends where nothing is changed but what a test names: the class as it stands, Area
     * one, and the reason.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @param  string  $area  The word of the area it is held in.
     * @return array<string, mixed>
     */
    private function moveSent(array $fields = [], string $area = 'area'): array
    {
        return ['idempotencyKey' => str_repeat('d', 32), 'type' => 'move', 'date' => $this->now->addDay()->format('Y-m-d'), 'startTime' => '18:00', 'endTime' => '20:00',
            'areas' => [['areaId' => A::id($area), 'startsAt' => '', 'endsAt' => '']], 'reason' => 'The saw is out for repair.', ...$fields];
    }

    public function test_the_card_offers_ask_to_move_and_ask_to_cancel_while_no_request_waits(): void
    {
        $this->signInTeaching();
        $this->scriptCard($this->taught());

        $page = $this->get(self::card('/options'));

        self::assertPortalPage($page);
        $page->assertSee('href="'.self::card('/change-requests/move').'" data-mh-modal data-mh-target="'.ShowTeachingCard::FOOT.'" data-testid="askToMove">Ask to move</a>', false)
            ->assertSee('href="'.self::card('/change-requests/cancel').'" data-mh-modal data-mh-target="'.ShowTeachingCard::FOOT.'" data-testid="askToCancel">Ask to cancel</a>', false)
            ->assertDontSee('data-testid="changeRequestPending"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests'));
    }

    public function test_while_a_request_waits_the_card_says_so_with_its_reason_and_day_and_withdraw_and_draws_no_buttons(): void
    {
        $this->signInTeaching();
        $this->scriptCard($this->taught('cancel'));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 200, A::list([$this->request('cancel')]));

        $page = $this->get(self::card('/options'));

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder(['Class options', 'You asked to cancel this class.', 'The saw is out for repair.', 'Asked '.$this->now->subDays(2)->format('l j F'), 'Withdraw']);
        $page->assertSee('action="'.self::card('/change-requests/'.A::id(self::REQUEST_WORD)).'"', false)->assertSee('name="_method" value="DELETE"', false);
        $page->assertDontSee('data-testid="askToMove"', false)->assertDontSee('data-testid="askToCancel"', false);
    }

    public function test_withdraw_withdraws_the_request_and_the_card_says_so_once(): void
    {
        $this->signInTeaching();
        $this->api->respond('DELETE', '/api/v1/sessionChangeRequests/'.A::id(self::REQUEST_WORD), 200, $this->request('move', ['state' => 'withdrawn']));

        $this->from(self::card())->delete(self::card('/change-requests/'.A::id(self::REQUEST_WORD)), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'])->assertRedirect(self::card());

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/sessionChangeRequests/'.A::id(self::REQUEST_WORD)));
        $this->scriptCard($this->taught());
        $this->get(self::card())->assertOk()->assertSee('data-testid="done"', false)->assertSeeText('Request withdrawn');
        $this->get(self::card())->assertOk()->assertDontSeeText('Request withdrawn');
    }

    public function test_withdraw_in_place_redraws_the_foot_of_the_card(): void
    {
        $this->signInTeaching();
        $this->api->respond('DELETE', '/api/v1/sessionChangeRequests/'.A::id(self::REQUEST_WORD), 200, $this->request('move', ['state' => 'withdrawn']));

        $this->call('DELETE', self::card('/change-requests/'.A::id(self::REQUEST_WORD)), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'], [], [], InPlace::pressed(ShowTeachingCard::FOOT, self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $this->scriptCard($this->taught());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::FOOT))->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-notice data-testid="done">Request withdrawn</div>', $html);

        $foot = InPlace::part((string) $this->get(self::card('/options'))->assertOk()->getContent(), 'cardFoot');
        $this->assertStringNotContainsString('data-testid="changeRequestPending"', $foot);
        $this->assertStringContainsString('data-mh-target="'.ShowTeachingCard::FOOT.'" data-testid="askToMove">Ask to move</a>', $foot);
    }

    public function test_ask_to_cancel_sent_from_the_modal_closes_into_the_foot_of_the_card_it_was_opened_over(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 201, $this->request('cancel'));

        $this->call('POST', self::card('/change-requests'), ['idempotencyKey' => str_repeat('e', 32), 'type' => 'cancel', 'reason' => 'Too few registered.'], [], [], InPlace::fromModal(self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $this->scriptCard($this->taught('cancel'));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 200, A::list([$this->request('cancel')]));
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::FOOT))->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-notice data-testid="done">Request sent</div>', $html);
        $this->assertStringContainsString('data-testid="changeRequestPending"', InPlace::part((string) $this->get(self::card('/options'))->assertOk()->getContent(), 'cardFoot'));
    }

    public function test_ask_to_move_draws_the_class_as_it_stands_and_the_areas_with_the_present_one_chosen(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());

        $page = $this->get(self::card('/change-requests/move'));

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder(['Ask to move', 'Woodshop basics', 'Date', 'Start time', 'End time', 'Areas', 'Area one', 'Laser lab', 'Reason', 'Send request']);
        $page->assertSeeInOrder(['name="date"', 'value="'.$this->now->addDay()->format('Y-m-d').'"', 'name="startTime"', 'value="18:00"', 'name="endTime"', 'value="20:00"'], false)
            ->assertSee('<option value="'.A::id('area').'" selected', false);
    }

    public function test_ask_to_move_offers_only_the_areas_the_class_books_where_no_read_gives_more_to_the_person(): void
    {
        $this->signInTeaching(false);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());

        $page = $this->get(self::card('/change-requests/move'))->assertOk();

        $page->assertSee('name="date"', false)->assertSee('name="areas[0][areaId]"', false)->assertSeeText('Area one')->assertDontSeeText('Laser lab');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/sessionScheduling'));
    }

    public function test_send_request_sends_the_times_and_areas_and_lands_on_the_card_which_says_so_once(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 201, $this->request('move'));
        $this->scriptCard($this->taught('move'));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 200, A::list([$this->request('move')]));

        $this->from(self::card('/change-requests/move'))->post(self::card('/change-requests'), $this->moveSent(['startTime' => '17:00']))->assertRedirect(self::card());

        $call = $this->api->callsTo('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests')[0];
        $this->assertSame(['type' => 'move', 'reason' => 'The saw is out for repair.',
            'startsAt' => $this->now->addDay()->setTime(17, 0)->format(C::MOMENT), 'endsAt' => $this->now->addDay()->setTime(20, 0)->format(C::MOMENT), 'areas' => [['areaId' => A::id('area')]],
        ], $call['body']);
        $this->assertSame(str_repeat('d', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->get(self::card())->assertOk()->assertSee('data-testid="done"', false)->assertSeeText('Request sent');
        $this->get(self::card('/options'))->assertOk()->assertSeeText('You asked to move this class.')->assertDontSeeText('Request sent');
    }

    public function test_where_the_program_states_its_length_ask_to_move_shows_the_end_and_sends_none(): void
    {
        $this->signInTeaching(lengthSeconds: 7200);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());

        $page = $this->get(self::card('/change-requests/move'))->assertOk();

        $page->assertDontSee('name="endTime"', false)->assertSee('data-testid="endShown"', false)->assertSeeTextInOrder(['End time', '8:00 pm']);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 201, $this->request('move'));
        $sent = $this->moveSent(['startTime' => '17:00']);
        unset($sent['endTime']);

        $this->from(self::card('/change-requests/move'))->post(self::card('/change-requests'), $sent)->assertRedirect(self::card());

        $this->assertSame(['type' => 'move', 'reason' => 'The saw is out for repair.',
            'startsAt' => $this->now->addDay()->setTime(17, 0)->format(C::MOMENT), 'areas' => [['areaId' => A::id('area')]],
        ], $this->api->callsTo('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests')[0]['body']);
    }

    public function test_where_the_length_cannot_be_known_end_time_is_a_field_and_the_servers_words_are_shown_at_it(): void
    {
        $this->signInTeaching(false);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $words = 'A class of Sample program is 2 hours long.';
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 400, A::refusal('invalidArgument', 'Some fields aren\'t valid. Check them and try again.', ['endsAt' => $words]));
        $sent = $this->moveSent(['endTime' => '21:00']);

        $this->from(self::card('/change-requests/move'))->post(self::card('/change-requests'), $sent)->assertRedirect(self::card('/change-requests/move'));

        $this->assertSame($this->now->addDay()->setTime(21, 0)->format(C::MOMENT), $this->api->callsTo('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests')[0]['body']['endsAt'] ?? null);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $page = $this->get(self::card('/change-requests/move'))->assertOk();
        $page->assertDontSee('data-testid="endShown"', false)->assertSeeTextInOrder(['End time', $words]);
        $page->assertSeeInOrder(['name="endTime"', 'value="21:00"'], false);
    }

    public function test_send_request_sends_the_times_with_the_areas_where_only_the_areas_changed(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 201, $this->request('move'));

        $this->from(self::card('/change-requests/move'))->post(self::card('/change-requests'), $this->moveSent(area: 'lab'))->assertRedirect(self::card());

        $this->assertSame(['type' => 'move', 'reason' => 'The saw is out for repair.',
            'startsAt' => $this->now->addDay()->setTime(18, 0)->format(C::MOMENT), 'endsAt' => $this->now->addDay()->setTime(20, 0)->format(C::MOMENT), 'areas' => [['areaId' => A::id('lab')]],
        ], $this->api->callsTo('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests')[0]['body']);
    }

    public function test_ask_to_cancel_asks_the_reason_and_sends_it(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 201, $this->request('cancel'));

        $form = $this->get(self::card('/change-requests/cancel'));
        self::assertPortalPage($form);
        $form->assertSeeTextInOrder(['Ask to cancel', 'Woodshop basics', 'Reason', 'Send request'])->assertDontSee('name="startTime', false);

        $this->from(self::card('/change-requests/cancel'))->post(self::card('/change-requests'), ['idempotencyKey' => str_repeat('e', 32), 'type' => 'cancel', 'reason' => 'Too few registered.'])->assertRedirect(self::card());

        $this->assertSame(['type' => 'cancel', 'reason' => 'Too few registered.'], $this->api->callsTo('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests')[0]['body']);
    }

    public function test_a_refusal_comes_back_to_the_form_in_the_servers_words_at_its_field_with_what_was_typed(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 400, A::refusal('invalidArgument', 'Some fields aren\'t valid. Check them and try again.', ['startsAt' => 'The start time must be in the future.']));
        $sent = $this->moveSent(['startTime' => '07:00']);

        $this->from(self::card('/change-requests/move'))->post(self::card('/change-requests'), $sent)->assertRedirect(self::card('/change-requests/move'));

        $page = $this->get(self::card('/change-requests/move'))->assertOk();
        $page->assertSee('data-testid="refusal"', false)->assertSeeTextInOrder(['Start time', 'The start time must be in the future.']);
        $page->assertSeeInOrder(['name="startTime"', 'value="07:00"'], false);
    }

    public function test_where_the_change_would_be_made_at_once_the_card_offers_move_and_cancel_class(): void
    {
        $this->signInTeaching();
        $this->scriptCard($this->taught(atOnce: true));

        $page = $this->get(self::card('/options'));

        $page->assertOk()
            ->assertSee('href="'.self::card('/change-requests/move').'" data-mh-modal data-mh-page data-testid="askToMove">Move</a>', false)
            ->assertSee('href="'.self::card('/change-requests/cancel').'" data-mh-modal data-mh-page data-testid="askToCancel">Cancel class</a>', false)
            ->assertDontSeeText('Ask to move');
    }

    public function test_where_the_change_would_be_made_at_once_move_and_cancel_class_stand_beside_a_request_that_waits(): void
    {
        $this->signInTeaching();
        $this->scriptCard($this->taught('cancel', true));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 200, A::list([$this->request('cancel')]));

        $page = $this->get(self::card('/options'));

        $page->assertOk()->assertSeeTextInOrder(['You asked to cancel this class.', 'Withdraw', 'Move', 'Cancel class']);
    }

    public function test_where_the_change_would_be_made_at_once_the_forms_read_move_this_class_and_cancel_this_class(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught(atOnce: true));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught(atOnce: true));

        $move = $this->get(self::card('/change-requests/move'));
        $cancel = $this->get(self::card('/change-requests/cancel'));

        self::assertPortalPage($move);
        $move->assertSeeTextInOrder(['Move this class', 'Woodshop basics', 'Reason', 'Move'])->assertDontSeeText('Ask to move')->assertDontSeeText('Send request')
            ->assertSee('name="mayMoveOrCancel" value="1"', false);
        self::assertPortalPage($cancel);
        $cancel->assertSeeTextInOrder(['Cancel this class', 'Woodshop basics', 'Reason', 'Cancel class'])->assertDontSeeText('Send request')
            ->assertSee('name="mayMoveOrCancel" value="1"', false);
    }

    public function test_a_move_made_at_once_lands_on_the_card_which_says_class_moved_once(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught(atOnce: true));
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 201, $this->request('move', ['automatic' => true, 'state' => 'approved']));
        $this->scriptCard($this->taught(atOnce: true));

        $this->from(self::card('/change-requests/move'))->post(self::card('/change-requests'), $this->moveSent(['mayMoveOrCancel' => '1', 'mayMessage' => false, 'maySetLinks' => false], 'lab'))->assertRedirect(self::card());

        $this->assertSame(['type' => 'move', 'reason' => 'The saw is out for repair.',
            'startsAt' => $this->now->addDay()->setTime(18, 0)->format(C::MOMENT), 'endsAt' => $this->now->addDay()->setTime(20, 0)->format(C::MOMENT), 'areas' => [['areaId' => A::id('lab')]],
        ], $this->api->callsTo('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests')[0]['body']);
        $this->get(self::card())->assertOk()->assertSee('data-testid="done"', false)->assertSeeText('Class moved')->assertDontSeeText('Request sent');
        $this->get(self::card())->assertOk()->assertDontSeeText('Class moved');
    }

    public function test_a_cancel_made_at_once_lands_on_teaching_which_says_class_canceled_once(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 201, $this->request('cancel', ['automatic' => true, 'state' => 'approved']));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));

        $this->from(self::card('/change-requests/cancel'))->post(self::card('/change-requests'), ['idempotencyKey' => str_repeat('e', 32), 'type' => 'cancel', 'reason' => 'Too few registered.', 'mayMoveOrCancel' => '1', 'mayMessage' => false, 'maySetLinks' => false])
            ->assertRedirect('http://localhost/portal/teaching');

        $this->get('/portal/teaching')->assertOk()->assertSee('data-testid="done"', false)->assertSeeText('Class canceled');
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->get('/portal/teaching')->assertOk()->assertDontSeeText('Class canceled');
    }

    public function test_where_someone_signed_up_meanwhile_the_card_says_the_request_went_to_an_admin_once(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 201, $this->request('cancel'));
        $this->scriptCard($this->taught('cancel'));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 200, A::list([$this->request('cancel')]));

        $this->from(self::card('/change-requests/cancel'))->post(self::card('/change-requests'), ['idempotencyKey' => str_repeat('e', 32), 'type' => 'cancel', 'reason' => 'Too few registered.', 'mayMoveOrCancel' => '1', 'mayMessage' => false, 'maySetLinks' => false])
            ->assertRedirect(self::card());

        $this->get(self::card())->assertOk()->assertSeeText(RequestChange::SENT);
        $this->get(self::card('/options'))->assertOk()->assertSeeText('You asked to cancel this class.')->assertDontSeeText('Someone has signed up');
    }

    public function test_a_double_booking_is_shown_with_move_anyway_which_sends_the_move_with_it_allowed(): void
    {
        $this->signInTeaching();
        $words = 'Laser lab is held then by Open night, from 6:00 pm to 9:00 pm.';
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught(atOnce: true));
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 409, A::refusal('areaClash', $words, ['areas' => $words]));
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests', 201, $this->request('move', ['automatic' => true, 'state' => 'approved']));
        $this->from(self::card('/change-requests/move'))->post(self::card('/change-requests'), $this->moveSent(['mayMoveOrCancel' => '1', 'mayMessage' => false, 'maySetLinks' => false], 'lab'))->assertRedirect(self::card('/change-requests/move'));

        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught(atOnce: true));
        $page = $this->get(self::card('/change-requests/move'))->assertOk();
        $page->assertSee('data-testid="doubleBooking"', false)->assertSeeTextInOrder(['Double booking', $words])
            ->assertSee('name="allowDoubleBooking" value="1" data-testid="moveAnyway">Move anyway</button>', false)
            ->assertSee('<option value="'.A::id('lab').'" selected', false);

        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught(atOnce: true));
        $this->from(self::card('/change-requests/move'))->post(self::card('/change-requests'), $this->moveSent(['mayMoveOrCancel' => '1', 'mayMessage' => false, 'maySetLinks' => false, 'allowDoubleBooking' => '1'], 'lab'))->assertRedirect(self::card());

        $this->assertSame(['type' => 'move', 'reason' => 'The saw is out for repair.',
            'startsAt' => $this->now->addDay()->setTime(18, 0)->format(C::MOMENT), 'endsAt' => $this->now->addDay()->setTime(20, 0)->format(C::MOMENT), 'areas' => [['areaId' => A::id('lab')]],
            'allowDoubleBooking' => true], $this->api->callsTo('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/changeRequests')[1]['body']);
    }

    public function test_the_teaching_list_marks_a_class_with_a_request_waiting(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([$this->taught('move')]));

        $page = $this->get('/portal/teaching');

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['Woodshop basics', 'data-testid="changeRequested">Move requested</span>'], false);
    }
}
