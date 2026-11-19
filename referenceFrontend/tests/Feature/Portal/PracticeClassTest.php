<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\ApiClient\ApiTransport;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\RoutedApiTransport;

/**
 * The practice class on the Teaching page (docs/design.md POR-21, POR-12, EVT-9, EVT-40, INS-2, CERT-15),
 * with the client faked: its row on the list, first, for a person Teaching is offered to and for nobody
 * else; the card drawn by the real view with every control at once; each case of the real card reached
 * by its press, each changing the session alone; submitting, refused and then taken; Start over; and
 * every practice route sent with a transport that answers the page frame's own reads and fails on any
 * other call.
 */
final class PracticeClassTest extends PortalTestCase
{
    /** The practice card's address. */
    private const string CARD = '/portal/teaching/practice';

    /** Now, for every test: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
    }

    public function test_the_list_draws_the_practice_class_first_for_an_instructor_and_alone_where_they_teach_nothing(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));

        $page = $this->get('/portal/teaching');

        self::assertPortalPage($page);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('<a class="list-group-item list-group-item-action" href="http://localhost/portal/teaching/practice" data-testid="practiceClass" data-mh-practice>', $html);
        $page->assertSeeTextInOrder(['Practice class', 'Practice', 'Made-up people.']);
        $this->assertStringContainsString('<span class="d-block fw-bold text-primary">Practice class</span>', $html);
        $this->assertStringContainsString('<span class="badge bg-primary text-primary-fg">Practice</span>', $html);
        $this->assertStringNotContainsString('data-testid="nothingToTeach"', $html, 'The practice class is the only row.');
        $this->assertMatchesRegularExpression('#<script src="/assets/portal/practice\.js\?v=\d+" defer></script>#', $html);
    }

    public function test_the_practice_class_is_drawn_before_the_classes_taught(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([C::event('woodClass', 'Woodshop basics', $this->now->setTime(18, 0), [
            'yours' => ['registrationId' => null, 'registrationState' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => null, 'paymentUnderWay' => false, 'fullRefundUntil' => null, 'mayCancel' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayTakeAttendance' => true, 'restsOn' => [], 'heldUp' => []],
            'instructors' => [['id' => $this->personId, 'name' => 'Sample Member', 'hasPhoto' => false]],
        ])]));

        $html = (string) $this->get('/portal/teaching')->assertOk()->getContent();

        $this->assertLessThan(strpos($html, 'data-testid="teachingClass"'), strpos($html, 'data-testid="practiceClass"'));
    }

    public function test_the_list_draws_no_practice_class_for_a_person_who_neither_teaches_nor_may_schedule_nor_where_the_list_was_refused(): void
    {
        $this->signInTeaching(false);
        $html = (string) $this->get('/portal/teaching')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-mh-practice', $html);
        $this->assertStringNotContainsString('practice.js', $html);
        $this->get(self::CARD)->assertNotFound();

        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 503, A::refusal('unavailable', 'The list could not be read just now.'));
        $html = (string) $this->get('/portal/teaching')->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="refusal"', $html);
        $this->assertStringNotContainsString('data-mh-practice', $html);
    }

    public function test_the_card_is_drawn_by_the_real_view_with_every_control_at_once_and_no_camera(): void
    {
        $this->signInTeaching();

        $page = $this->get(self::CARD);

        self::assertPortalPage($page);
        $html = (string) $page->getContent();
        $page->assertSeeTextInOrder(['Practice class', 'Practice class. These people are made up, and nothing here is saved, charged or sent.', 'Start over']);
        foreach (['startClass', 'scanPanelButton', 'addWalkIn', 'submitBox', 'askToMove', 'askToCancel', 'rosterRowCheckIn', 'rosterRowNoShow', 'rosterRowCompletion', 'rosterRowCheckId'] as $control) {
            $this->assertStringContainsString('data-testid="'.$control.'"', $html, $control.' is drawn.');
        }
        $page->assertSeeTextInOrder(['Person with guests', '3 guests', 'Person without a waiver', 'Waiver not signed', 'Person without an ID check', 'ID not checked', 'Sample Person']);
        $page->assertDontSeeText('Walk-in Person');
        $this->assertStringContainsString('<button type="submit" form="scanForm" class="btn btn-primary w-100 mh-scan__button" data-testid="scanPanelButton">', $html);
        $this->assertStringContainsString('action="http://localhost/portal/teaching/practice/scan" id="scanForm"', $html);
        $this->assertStringNotContainsString('<video', $html);
        $this->assertStringNotContainsString('data-mh-scan', $html);
        $this->assertStringNotContainsString('id="scanNoCamera"', $html);
        $this->assertStringNotContainsString('scan.js', $html);
        $this->assertStringNotContainsString('camera.js', $html);
        $this->assertStringNotContainsString('rosterRowOrientationPhoto', $html, 'There is no photo.');
        $page->assertSeeText('Submit attendance and end class');
        $page->assertSeeText('0 checked in, 0 completed, 4 did not come.');
        $page->assertSeeTextInOrder(['When', 'Registered', '4, and 3 guests']);
        $this->assertStringContainsString('action="http://localhost/portal/teaching/practice/people/sample/checkIn"', $html);
    }

    public function test_too_early_by_a_button_asks_once_and_once_confirmed_nothing_asks_again_until_start_over(): void
    {
        $this->signInTeaching();
        $this->get(self::CARD)->assertOk();
        $early = 'This class starts '.$this->now->format('l, F j').' at 2:00 pm.';

        $this->put(self::CARD.'/start')->assertRedirect(self::CARD);
        $html = (string) $this->get(self::CARD)->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="earlyCheckIn"', $html);
        $this->assertStringContainsString(e($early.' Start it anyway?'), $html);
        $this->assertStringContainsString('action="http://localhost/portal/teaching/practice/start"', $html);
        $this->assertStringContainsString('data-testid="startClass"', $html, 'Not started yet.');

        $this->put(self::CARD.'/start', ['allowEarly' => '1'])->assertRedirect(self::CARD);
        $page = $this->get(self::CARD)->assertOk();
        $page->assertSeeText('Started 12:00 pm');
        $this->assertStringNotContainsString('data-testid="startClass"', (string) $page->getContent());
        $this->assertStringNotContainsString('data-testid="earlyCheckIn"', (string) $page->getContent());

        $this->post(self::CARD.'/people/sample/checkIn')->assertRedirect(self::CARD);
        $this->assertStringNotContainsString('data-testid="earlyCheckIn"', (string) $this->get(self::CARD)->getContent(), 'Confirmed once.');

        $this->delete(self::CARD)->assertRedirect(self::CARD);
        $this->post(self::CARD.'/people/guests/checkIn')->assertRedirect(self::CARD);
        $html = (string) $this->get(self::CARD)->getContent();
        $this->assertStringContainsString(e($early.' Check in anyway?'), $html);
        $this->assertStringContainsString('action="http://localhost/portal/teaching/practice/people/guests/checkIn"', $html);
        $this->assertStringContainsString('data-testid="startClass"', $html, 'Start over forgot the start.');
    }

    public function test_too_early_by_a_scan_is_said_in_the_panel_and_its_check_in_confirms_the_meeting(): void
    {
        $this->signInTeaching();

        $this->post(self::CARD.'/scan', ['credential' => ''])->assertRedirect(self::CARD);
        $html = (string) $this->get(self::CARD)->getContent();
        $this->assertStringContainsString(e('This class starts '.$this->now->format('l, F j').' at 2:00 pm. Check in anyway?'), $html);
        $this->assertStringContainsString('form="scanEarly" class="btn btn-primary" data-testid="scanEarly">Check in</button>', $html);

        $this->post(self::CARD.'/scan', ['allowEarly' => '1'])->assertRedirect(self::CARD);
        $this->get(self::CARD)->assertSeeText('Scan the code again to check them in.');

        $this->post(self::CARD.'/scan')->assertRedirect(self::CARD);
        $this->get(self::CARD)->assertSeeText('Sample Person is checked in.');
    }

    public function test_the_scans_answer_in_order_and_then_round_again(): void
    {
        $this->signInTeaching();
        $this->confirmEarly();
        $tomorrow = $this->now->modify('+1 day')->format('l, F j');
        $answers = [
            ['Sample Person is checked in.', 'accepted'],
            ['Sample Person was already checked in at 12:00 PM.', 'warning'],
            ['Person without a waiver has arrived. Waiver not signed.', 'warning'],
            ['This pass is for another class, Sample Class, on '.$tomorrow.'.', 'refused'],
            ['That registration was canceled.', 'refused'],
            ['This person is not registered for this class.', 'refused'],
            ['This code is not known. Ask the person to show their badge or their pass again.', 'refused'],
            ['Sample Person is checked in.', 'accepted'],
        ];

        foreach ($answers as $at => [$words, $tone]) {
            $this->post(self::CARD.'/scan')->assertRedirect(self::CARD);
            $html = (string) $this->get(self::CARD)->getContent();
            $this->assertMatchesRegularExpression('#mh-scan__answer--'.$tone.'" role="status" data-testid="scanPanelAnswer">.*?'.preg_quote(e($words), '#').'#s', $html, 'Answer '.($at + 1).'.');
            $this->assertSame($at === 5, str_contains($html, 'data-testid="scanWalkIn"'), 'Add a walk-in only under not registered.');
            if ($at === 0) {
                $this->assertStringContainsString('Checked in <time', $this->rowOf($html, 'Sample Person'));
            }
            if ($at === 2) {
                $this->assertStringContainsString('Arrived, waiver not signed', $this->rowOf($html, 'Person without a waiver'));
            }
        }
    }

    public function test_each_mark_of_a_row_and_its_undo_changes_the_row(): void
    {
        $this->signInTeaching();
        $this->confirmEarly();
        $guests = self::CARD.'/people/guests';

        $this->post($guests.'/checkIn')->assertRedirect(self::CARD);
        $row = $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person with guests');
        $this->assertStringContainsString('Checked in <time', $row);
        $this->assertStringContainsString('Guests here: 3 of 3', $row);

        $this->patch($guests.'/checkIn', ['guestsPresent' => '2'])->assertRedirect(self::CARD);
        $this->assertStringContainsString('Guests here: 2 of 3', $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person with guests'));
        $this->patch($guests.'/checkIn', ['guestsPresent' => '3'])->assertRedirect(self::CARD);
        $this->assertStringContainsString('Guests here: 3 of 3', $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person with guests'));

        $this->patch($guests.'/checkIn', ['late' => '1'])->assertRedirect(self::CARD);
        $this->patch($guests.'/checkIn', ['leftEarly' => '1'])->assertRedirect(self::CARD);
        $row = $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person with guests');
        $this->assertSame(2, substr_count($row, 'aria-pressed="true"'), 'Late and Left early are set.');

        $this->put($guests.'/completion')->assertRedirect(self::CARD);
        $page = $this->get(self::CARD);
        $row = $this->rowOf((string) $page->getContent(), 'Person with guests');
        $this->assertStringContainsString('Completed', $row);
        $this->assertStringContainsString('data-testid="rosterRowEarned">Practice certification</span>', $row);
        $page->assertSeeText('1 checked in, 1 completed, 3 did not come.');
        $this->delete($guests.'/completion')->assertRedirect(self::CARD);
        $this->assertStringNotContainsString('Completed', $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person with guests'));

        $this->delete($guests.'/checkIn')->assertRedirect(self::CARD);
        $this->assertStringContainsString('Not checked in', $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person with guests'));

        $this->put($guests.'/noShow')->assertRedirect(self::CARD);
        $this->assertStringContainsString('No-show', $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person with guests'));
        $this->delete($guests.'/noShow')->assertRedirect(self::CARD);
        $this->assertStringContainsString('Not checked in', $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person with guests'));

        $this->post(self::CARD.'/people/noWaiver/checkIn')->assertRedirect(self::CARD);
        $this->assertStringContainsString('Arrived, waiver not signed', $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person without a waiver'));
    }

    public function test_check_id_is_the_real_form_with_the_document_type_and_no_photo_then_the_row_says_id_checked(): void
    {
        $this->signInTeaching();
        $form = self::CARD.'/people/noIdCheck/identityCheck';

        $page = $this->get($form);

        $page->assertOk()->assertSeeTextInOrder(['Check ID', 'Person without an ID check', 'Document type', 'Driving license', 'ID card', 'Passport']);
        $this->assertStringNotContainsString('identityCheckCamera', (string) $page->getContent());
        $this->get(self::CARD.'/people/sample/identityCheck')->assertNotFound();

        $this->post($form, ['documentType' => 'passport'])->assertRedirect(self::CARD);
        $row = $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person without an ID check');
        $this->assertStringContainsString('ID checked', $row);
        $this->assertStringNotContainsString('rosterRowCheckId', $row);
        $this->assertStringNotContainsString('rosterRowOrientationPhoto', $row);
    }

    public function test_the_walk_in_opens_a_practice_code_and_each_other_press_moves_it_on_and_a_second_code_runs_out(): void
    {
        $this->signInTeaching();
        $this->confirmEarly();

        $this->post(self::CARD.'/walkInCodes')->assertRedirect(self::CARD);
        $html = (string) $this->get(self::CARD)->getContent();
        $this->assertStringContainsString('<span data-mh-walk-in-code="Practice code"></span>', $html);
        $this->assertStringContainsString('data-mh-walk-in-live="false"', $html);
        $this->assertMatchesRegularExpression('#<script src="/assets/portal/walkIn\.js\?v=\d+" defer></script>#', $html);
        $this->assertStringContainsString('data-testid="codePanelNewCode">New code</button>', $html);

        $this->post(self::CARD.'/walkInCodes')->assertRedirect(self::CARD);
        $this->assertStringContainsString('data-mh-walk-in-code="Practice code"', (string) $this->get(self::CARD)->getContent(), 'New code is open.');

        $this->delete(self::CARD.'/walkInCode')->assertRedirect(self::CARD);
        $this->assertStringNotContainsString('data-testid="codePanel"', (string) $this->get(self::CARD)->getContent(), 'Closed.');

        $this->post(self::CARD.'/walkInCodes');
        $this->put(self::CARD.'/people/sample/noShow');
        $page = $this->get(self::CARD);
        $page->assertSeeText('A person is paying.');
        $page->assertSeeText('A person is still paying. They won\'t be on this roster if you submit now.');
        $this->assertStringContainsString('data-testid="walkInPaying"', (string) $page->getContent());

        $this->delete(self::CARD.'/people/sample/noShow');
        $page = $this->get(self::CARD);
        $page->assertSeeText('Walk-in Person is on the roster. Check them in.');
        $this->assertStringContainsString('Not checked in', $this->rowOf((string) $page->getContent(), 'Walk-in Person'));
        $this->assertStringNotContainsString('data-testid="walkInPaying"', (string) $page->getContent());

        $this->post(self::CARD.'/walkInCodes');
        $this->post(self::CARD.'/people/walkIn/checkIn');
        $page = $this->get(self::CARD);
        $page->assertSeeText('The code ran out. Nobody used it.');
        $this->assertStringContainsString('Checked in <time', $this->rowOf((string) $page->getContent(), 'Walk-in Person'));
    }

    public function test_submit_is_refused_while_a_person_marked_completed_has_no_id_check_then_taken_and_the_state_is_cleared(): void
    {
        $this->signInTeaching();
        $this->confirmEarly();
        $this->post(self::CARD.'/people/noIdCheck/checkIn');
        $this->put(self::CARD.'/people/noIdCheck/completion');

        $this->post(self::CARD.'/attendanceSubmission')->assertRedirect(self::CARD);
        $html = (string) $this->get(self::CARD)->getContent();
        $this->assertStringContainsString('data-code="identityCheckNeeded"', $html);
        $this->assertStringContainsString('A person marked as completed has no ID check on record. Record their ID check, or clear the mark, before submitting attendance.', $html);
        $this->assertLessThan(strpos($html, 'id="cardFacts"'), strpos($html, 'data-code="identityCheckNeeded"'), 'At the top.');

        $this->post(self::CARD.'/people/noIdCheck/identityCheck', ['documentType' => 'idCard']);
        $this->post(self::CARD.'/attendanceSubmission')->assertRedirect('http://localhost/portal/teaching');
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $html = (string) $this->get('/portal/teaching')->assertOk()->getContent();
        $this->assertStringContainsString('<div class="alert alert-success" role="status" data-testid="practiceDone" data-mh-practice-done>Practice attendance submitted. Nothing was saved.</div>', $html);
        $this->assertStringNotContainsString('data-mh-practice-done', (string) $this->get('/portal/teaching')->getContent(), 'Said once.');

        $this->assertStringContainsString('Not checked in', $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person without an ID check'), 'The state is cleared.');
    }

    public function test_start_over_forgets_every_press(): void
    {
        $this->signInTeaching();
        $this->confirmEarly();
        $this->post(self::CARD.'/people/sample/checkIn');
        $this->post(self::CARD.'/walkInCodes');

        $this->delete(self::CARD)->assertRedirect(self::CARD);

        $html = (string) $this->get(self::CARD)->getContent();
        $this->assertStringContainsString('Not checked in', $this->rowOf($html, 'Sample Person'));
        $this->assertStringNotContainsString('data-testid="codePanel"', $html);
        $this->post(self::CARD.'/scan');
        $this->get(self::CARD)->assertSeeText('Check in anyway?');
    }

    public function test_a_request_to_move_is_the_real_form_and_once_sent_waits_with_its_reason_and_withdraw(): void
    {
        $this->signInTeaching();

        $form = $this->get(self::CARD.'/changeRequests/move')->assertOk();
        $form->assertSeeTextInOrder(['Ask to move', 'Practice class', 'Date', 'Start time', 'End time', 'Reason', 'Send request']);
        $this->assertStringContainsString('action="http://localhost/portal/teaching/practice/changeRequests"', (string) $form->getContent());
        $this->get(self::CARD.'/changeRequests/cancel')->assertOk()->assertSeeTextInOrder(['Ask to cancel', 'Reason', 'Send request']);

        $this->post(self::CARD.'/changeRequests', ['type' => 'move', 'reason' => 'The room is taken.'])->assertRedirect(self::CARD);
        $page = $this->get(self::CARD);
        $page->assertSeeTextInOrder(['Request sent', 'You asked to move this class.', 'The room is taken.', 'Asked '.$this->now->format('l j F'), 'Withdraw']);
        $html = (string) $page->getContent();
        $this->assertStringNotContainsString('data-testid="askToMove"', $html);
        $this->assertStringNotContainsString('data-testid="askToCancel"', $html);

        $this->delete(self::CARD.'/changeRequests')->assertRedirect(self::CARD);
        $page = $this->get(self::CARD);
        $page->assertSeeText('Request withdrawn');
        $this->assertStringNotContainsString('data-testid="changeRequestPending"', (string) $page->getContent());
        $this->assertStringContainsString('data-testid="askToMove"', (string) $page->getContent());
    }

    public function test_every_practice_route_calls_nothing_beyond_the_page_frames_own_reads(): void
    {
        $this->signInTeaching();
        $this->api = new RoutedApiTransport;
        $this->app->instance(ApiTransport::class, $this->api);
        $frame = ['GET /api/v1/tokens/current', 'GET /api/v1/organization', 'GET /api/v1/people/'.$this->personId];
        $this->api->fallback('GET', '/api/v1/tokens/current', 200, ['teaching' => true] + A::currentToken($this->personId, $this->sessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->fallback('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
        $person = self::CARD.'/people/sample';
        $sent = [
            ['GET', self::CARD], ['PUT', self::CARD.'/start'], ['PUT', self::CARD.'/start', ['allowEarly' => '1']], ['POST', self::CARD.'/scan'], ['POST', self::CARD.'/scan', ['allowEarly' => '1']],
            ['POST', $person.'/checkIn'], ['PATCH', $person.'/checkIn', ['late' => '1']], ['DELETE', $person.'/checkIn'], ['PUT', $person.'/noShow'], ['DELETE', $person.'/noShow'],
            ['PUT', $person.'/completion'], ['DELETE', $person.'/completion'], ['GET', self::CARD.'/people/noIdCheck/identityCheck'], ['POST', self::CARD.'/people/noIdCheck/identityCheck', ['documentType' => 'passport']],
            ['POST', self::CARD.'/walkInCodes'], ['DELETE', self::CARD.'/walkInCode'], ['GET', self::CARD.'/changeRequests/move'], ['GET', self::CARD.'/changeRequests/cancel'],
            ['POST', self::CARD.'/changeRequests', ['type' => 'cancel', 'reason' => 'Unwell.']], ['DELETE', self::CARD.'/changeRequests'], ['POST', self::CARD.'/attendanceSubmission'], ['DELETE', self::CARD],
        ];

        foreach ($sent as $request) {
            $response = $this->call($request[0], $request[1], $request[2] ?? []);
            $this->assertContains($response->getStatusCode(), [200, 303], $request[0].' '.$request[1]);
        }

        $this->assertNotSame([], $this->api->calls, 'The frame read who is signed in.');
        $called = array_unique(array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls));
        $this->assertSame([], array_values(array_diff($called, $frame)), 'Nothing but the frame\'s reads.');
    }

    /**
     * Sign a person in, whose read of who is calling says whether they teach a class that counts now.
     *
     * @param  bool  $teaching  Whether they teach.
     */
    private function signInTeaching(bool $teaching = true): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->answer('GET', '/api/v1/tokens/current', 200, ['teaching' => $teaching] + A::currentToken($this->personId, $this->sessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * Open the card, and confirm the meeting early by the scan panel's Check in.
     */
    private function confirmEarly(): void
    {
        $this->get(self::CARD)->assertOk();
        $this->post(self::CARD.'/scan', ['allowEarly' => '1'])->assertRedirect(self::CARD);
        $this->get(self::CARD)->assertOk();
    }

    /**
     * The row of one person on a card, as drawn.
     *
     * @param  string  $html  The card.
     * @param  string  $name  The person's name.
     */
    private function rowOf(string $html, string $name): string
    {
        preg_match_all('#<li class="mh-roster__row[^"]*" data-testid="rosterRow">.*?</li>#s', $html, $rows);
        foreach ($rows[0] as $row) {
            if (str_contains($row, 'data-testid="rosterRowName">'.$name.'</span>')) {
                return $row;
            }
        }
        $this->fail('No row of '.$name.'.');
    }
}
