<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\ApiClient\ApiTransport;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\AnswerModal;
use App\Services\Portal\PracticeClass;
use App\Services\Portal\TeachingTime;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\RoutedApiTransport;

/**
 * The practice class on the Teaching page (docs/design.md POR-21, POR-12, EVT-9, EVT-40, INS-2, AGR-6),
 * with the client faked: its row on the list, first, for a person Teaching is offered to and for nobody
 * else; the card drawn by the real view in the order an instructor works, with nothing of an ID check;
 * Start class, Mark completed and Submit tried in order, and the card once submitted; each case of the
 * real card reached by its press, the person's sheet and the waiting row among them, each changing the
 * session alone; Start over; and every practice route sent with a transport that answers the page
 * frame's own reads and fails on any other call.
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
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
    }

    public function test_the_list_draws_the_practice_class_first_for_an_instructor_and_alone_where_they_teach_nothing(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));

        $page = $this->get('/portal/teaching');

        self::assertPortalPage($page);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('<a class="list-group-item list-group-item-action" href="http://localhost/portal/teaching/practice" data-testid="practiceClass" data-mh-practice data-mh-practice-taken="unknown">', $html);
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
            'yours' => ['registrationId' => null, 'registrationState' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'fullRefundUntil' => null, 'mayCancel' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'noShow' => null, 'mayTakeAttendance' => true, 'restsOn' => [], 'heldUp' => []],
            'instructors' => [['id' => $this->personId, 'etag' => '"r2e938b241c1250ac8f734c79106e64bf"', 'name' => 'Sample Member', 'hasPhoto' => false]],
        ])]));

        $html = (string) $this->get('/portal/teaching')->assertOk()->getContent();

        $this->assertLessThan(strpos($html, 'data-testid="teachingClass"'), strpos($html, 'data-testid="practiceClass"'));
    }

    public function test_the_list_draws_no_practice_class_for_a_person_who_neither_teaches_nor_may_schedule(): void
    {
        $this->signInTeaching(false);
        $html = (string) $this->get('/portal/teaching')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-mh-practice', $html);
        $this->assertStringNotContainsString('practice.js', $html);
        $this->get(self::CARD)->assertNotFound();
    }

    public function test_the_list_draws_no_practice_class_where_the_list_was_refused(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 503, A::refusal('unavailable', 'The list could not be read just now.'));
        $html = (string) $this->get('/portal/teaching')->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="refusal"', $html);
        $this->assertStringNotContainsString('data-mh-practice', $html);
    }

    public function test_the_card_is_drawn_by_the_real_view_in_the_order_an_instructor_works_with_no_camera_and_nothing_of_an_id_check(): void
    {
        $this->signInTeaching();

        $page = $this->get(self::CARD);

        self::assertPortalPage($page);
        $html = (string) $page->getContent();
        $page->assertSeeTextInOrder(['Practice class. These people are made up, and nothing here is saved, charged or sent.', 'Start over', 'Practice class', '0', 'of 3 here', '3 guests', 'Start class', 'Scan a code', 'Add a walk-in', 'Not here yet (3)', 'Person with guests', 'with 3 guests', 'Person without a waiver', 'Waiver not signed', 'Sample Person', 'Submit attendance and end class', 'Ask to move', 'Ask to cancel']);
        foreach (['startClass', 'scanPanelButton', 'addWalkIn', 'submitBox', 'askToMove', 'askToCancel', 'rosterRowCheckIn', 'rosterRowMore'] as $control) {
            $this->assertStringContainsString('data-testid="'.$control.'"', $html, $control.' is drawn.');
        }
        foreach (['Walk-in Person', 'ID', 'Mark completed'] as $absent) {
            $this->assertStringNotContainsString($absent, strip_tags(self::withoutTour($html)), $absent.' is not drawn.');
        }
        $this->assertStringContainsString('<button type="submit" form="scanForm" class="btn btn-primary w-100 mh-scan__button" data-testid="scanPanelButton">', $html);
        $this->assertStringContainsString('action="http://localhost/portal/teaching/practice/scan" id="scanForm"', $html);
        foreach (['<video', 'data-mh-scan', 'id="scanNoCamera"', 'scan.js', 'camera.js', 'identityCheck'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $page->assertSeeText('0 checked in, 0 completed, 3 did not come.');
        $this->assertStringContainsString('action="http://localhost/portal/teaching/practice/people/sample/checkIn"', $html);
        $this->assertStringContainsString('href="http://localhost/portal/teaching/practice/people/sample" data-mh-modal data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="rosterRowMore"', $html);
        $this->get(self::CARD.'/people/noIdCheck/identityCheck')->assertNotFound();
    }

    public function test_start_class_mark_completed_and_submit_are_tried_in_order_and_the_card_is_then_drawn_as_submitted(): void
    {
        $this->signInTeaching();
        $this->get(self::CARD)->assertOk();

        $this->put(self::CARD.'/start')->assertRedirect(self::CARD);
        $page = $this->get(self::CARD);
        $page->assertSeeText('Started '.$this->now->format('g:i a'))->assertDontSee('data-testid="startClass"', false);

        $this->post(self::CARD.'/people/sample/checkIn')->assertRedirect(self::CARD);
        $page = $this->get(self::CARD);
        $page->assertSeeTextInOrder(['Sample Person is checked in.', '1', 'of 3 here', 'Not here yet (2)', 'Here (1)', 'Sample Person', 'Mark completed']);
        $this->assertStringNotContainsString('Mark completed', substr((string) $page->getContent(), 0, (int) strpos((string) $page->getContent(), 'data-testid="hereGroup"')), 'Only a person here is marked completed.');

        $this->put(self::CARD.'/people/sample/completion')->assertRedirect(self::CARD);
        $row = $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Sample Person');
        $this->assertStringContainsString('aria-pressed="true"', $row);
        $this->assertStringContainsString('Completed', $row);

        $this->post(self::CARD.'/attendanceSubmission')->assertRedirect(self::CARD);
        $page = $this->get(self::CARD);
        $html = (string) $page->getContent();
        $page->assertSeeTextInOrder(['Attendance submitted', '1 checked in, 1 completed, 2 did not come.', 'Started', 'Ended', 'Here (1)', 'Sample Person', 'Completed', 'Did not come (2)', 'Person with guests', 'Person without a waiver']);
        $this->assertStringContainsString('data-testid="practiceStartOver"', $html);
        foreach (['scanPanelButton', 'addWalkIn', 'submitBox', 'rosterRowMore', 'rosterRowCheckIn', 'askToMove'] as $gone) {
            $this->assertStringNotContainsString('data-testid="'.$gone.'"', $html, $gone.' is gone once submitted.');
        }

        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $list = (string) $this->get('/portal/teaching')->assertOk()->getContent();
        $this->assertStringContainsString('<div class="alert alert-success" role="status" data-testid="practiceDone" data-mh-practice-done>Practice attendance submitted. Nothing was saved.</div>', $list);
        $this->assertStringNotContainsString('data-mh-practice-done', (string) $this->get('/portal/teaching')->getContent(), 'Said once.');
        $this->get(self::CARD)->assertSeeText('Not here yet (3)');
    }

    public function test_the_scans_answer_in_order_and_then_round_again(): void
    {
        $this->signInTeaching();
        $this->get(self::CARD)->assertOk();
        $tomorrow = $this->now->modify('+1 day')->format('l, F j');
        $answers = [
            ['Sample Person is checked in.', 'accepted'],
            ['Sample Person was already checked in at 12:00 PM.', 'warning'],
            ['Person without a waiver has arrived. They can\'t be checked in until they sign the waiver.', 'warning'],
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
                $this->assertStringContainsString('<time', $this->rowOf($html, 'Sample Person'));
            }
            if ($at === 2) {
                $this->assertStringContainsString('Waiting on the waiver', $this->rowOf($html, 'Person without a waiver'));
            }
        }
    }

    public function test_the_person_without_a_waiver_waits_at_the_top_and_once_they_sign_moves_to_here(): void
    {
        $this->signInTeaching();
        $this->get(self::CARD)->assertOk();

        $this->post(self::CARD.'/people/noWaiver/checkIn')->assertRedirect(self::CARD);
        $page = $this->get(self::CARD);
        $page->assertSeeTextInOrder(['Person without a waiver has arrived. They can\'t be checked in until they sign the waiver.', '1 waiting on the waiver', 'Waiting on the waiver (1)', 'Person without a waiver', 'Ask them to sign it on their phone.', 'Not here yet (2)']);
        $row = $this->rowOf((string) $page->getContent(), 'Person without a waiver');
        $this->assertSame(1, substr_count($row, '<form'), 'Show code to sign alone, and More.');
        $this->assertStringContainsString('>Show code to sign<span', $row);

        $sheet = $this->get(self::CARD.'/people/noWaiver')->assertOk();
        $sheet->assertSee('data-mh-modal-body', false)->assertSeeTextInOrder(['Person without a waiver', 'Waiting on the waiver.', 'Undo', 'They signed it', 'Close']);
        $this->put(self::CARD.'/people/noWaiver/waiver', ['fromSheet' => '1'])->assertRedirect(self::CARD);

        $page = $this->get(self::CARD);
        $page->assertSeeTextInOrder(['1', 'of 3 here', 'Not here yet (2)', 'Here (1)', 'Person without a waiver']);
        $this->assertStringNotContainsString('Waiting on the waiver', strip_tags(self::withoutTour((string) $page->getContent())));
        $this->assertStringContainsString('<time', $this->rowOf((string) $page->getContent(), 'Person without a waiver'));
        $this->assertStringNotContainsString('They signed it', (string) $this->get(self::CARD.'/people/sample')->getContent(), 'Only the waiting row stands for signing.');
    }

    public function test_show_code_to_sign_draws_the_practice_code_and_they_signed_it_says_so_in_the_panel(): void
    {
        $this->signInTeaching();
        $this->get(self::CARD)->assertOk();
        $this->post(self::CARD.'/people/noWaiver/checkIn')->assertRedirect(self::CARD);
        $this->assertStringContainsString('action="http://localhost/portal/teaching/practice/people/noWaiver/signatureRequests"', $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person without a waiver'));

        $this->post(self::CARD.'/people/noWaiver/signatureRequests', ['delivery' => 'code'])->assertRedirect(self::CARD);
        $html = (string) $this->get(self::CARD)->assertOk()->getContent();
        $this->assertStringContainsString('<span data-mh-walk-in-code="Practice code to sign"></span>', $html);
        $this->assertStringContainsString('<li>For Person without a waiver only. The code lasts 10 minutes.</li>', $html);
        $this->assertStringContainsString('<form method="post" action="http://localhost/portal/teaching/practice/people/noWaiver/signatureRequests" id="signingNewCode" data-mh-target="'.ShowTeachingCard::ROSTER.'">', $html);
        $this->assertStringContainsString('<form method="post" action="http://localhost/portal/teaching/practice/signingCode" id="signingClose" data-mh-target="'.ShowTeachingCard::ROSTER.'">', $html);
        $this->assertStringNotContainsString('data-mh-read-again', $html, 'The practice card is never read again.');

        $this->put(self::CARD.'/people/noWaiver/waiver', ['fromSheet' => '1'])->assertRedirect(self::CARD);
        $page = $this->get(self::CARD)->assertOk();
        $page->assertSeeText('Person without a waiver signed and is checked in.')->assertSeeTextInOrder(['Here (1)', 'Person without a waiver']);
        $this->assertStringNotContainsString('data-mh-walk-in-code="Practice code to sign"', (string) $page->getContent());

        $this->post(self::CARD.'/people/sample/checkIn')->assertRedirect(self::CARD);
        $this->assertStringNotContainsString('data-testid="signingCodePanel"', (string) $this->get(self::CARD)->getContent(), 'Said once.');
    }

    public function test_email_the_link_shows_the_practice_address_sets_the_line_and_start_over_clears_both(): void
    {
        $this->signInTeaching();
        $this->get(self::CARD)->assertOk();
        $this->post(self::CARD.'/people/noWaiver/checkIn')->assertRedirect(self::CARD);

        $this->get(self::CARD.'/people/noWaiver')->assertOk()->assertSeeTextInOrder(['Person without a waiver', 'Email the link', 'Send to p•••@e•••.com', 'Or another email address', 'Send', 'Undo', 'They signed it']);
        $this->post(self::CARD.'/people/noWaiver/signatureRequests', ['delivery' => 'email', 'fromSheet' => '1'])->assertRedirect(self::CARD);
        $page = $this->get(self::CARD)->assertOk();
        $page->assertSeeText('Link sent.');
        $this->assertStringContainsString('Link sent to p•••@e•••.com at '.$this->now->format('g:i'), $this->rowOf((string) $page->getContent(), 'Person without a waiver'));

        $this->post(self::CARD.'/people/noWaiver/signatureRequests', ['delivery' => 'email', 'email' => 'typed@example.org', 'fromSheet' => '1'])->assertRedirect(self::CARD);
        $this->assertStringContainsString('Link sent to the address you typed at '.$this->now->format('g:i'), $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person without a waiver'));
        $this->post(self::CARD.'/people/noWaiver/signatureRequests', ['delivery' => 'code'])->assertRedirect(self::CARD);

        $this->delete(self::CARD)->assertRedirect(self::CARD);
        $html = (string) $this->get(self::CARD)->assertOk()->getContent();
        $this->assertStringNotContainsString('Link sent', $html);
        $this->assertStringNotContainsString('data-testid="signingCodePanel"', $html);
        $this->assertSame([], array_values(array_filter($this->api->calls, static fn (array $call): bool => str_contains($call['path'], 'signatureRequests'))), 'Nothing is made or sent.');
    }

    public function test_more_marks_late_and_lowers_the_guests_in_two_presses_each_and_each_undo_changes_the_row(): void
    {
        $this->signInTeaching();
        $guests = self::CARD.'/people/guests';
        $this->get(self::CARD)->assertOk();

        $this->post($guests.'/checkIn')->assertRedirect(self::CARD);
        $row = $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person with guests');
        $this->assertStringContainsString('3 guests here', $row);
        $this->assertStringContainsString('href="http://localhost/portal/teaching/practice/people/guests" data-mh-modal', $row);

        $sheet = $this->get($guests)->assertOk();
        $sheet->assertSeeTextInOrder(['Person with guests', 'Checked in', 'Guests here: 3 of 3', 'Fewer', 'Late', 'Left early', 'Undo check-in']);
        $this->patch($guests.'/checkIn', ['guestsPresent' => '2', 'fromSheet' => '1'])->assertRedirect($guests);
        $this->assertStringContainsString('2 of 3 guests here', $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person with guests'));

        $this->get($guests)->assertOk()->assertSee('name="late" value="1"', false);
        $this->patch($guests.'/checkIn', ['late' => '1', 'fromSheet' => '1'])->assertRedirect(self::CARD);
        $this->assertStringContainsString('<span class="mh-roster__mark">Late</span>', $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person with guests'));
        $this->get($guests)->assertOk()->assertSee('aria-pressed="true"', false)->assertSee('name="late" value="0"', false);

        $this->delete($guests.'/checkIn', ['fromSheet' => '1'])->assertRedirect(self::CARD);
        $html = (string) $this->get(self::CARD)->getContent();
        $this->assertStringContainsString('Check in', $this->rowOf($html, 'Person with guests'));

        $this->get($guests)->assertOk()->assertSeeTextInOrder(['Not here yet.', 'No-show']);
        $this->put($guests.'/noShow', ['fromSheet' => '1'])->assertRedirect(self::CARD);
        $this->assertStringContainsString('No-show', $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person with guests'));
        $this->get($guests)->assertOk()->assertSeeText('Undo no-show');
        $this->delete($guests.'/noShow', ['fromSheet' => '1'])->assertRedirect(self::CARD);
        $this->assertStringNotContainsString('No-show', $this->rowOf((string) $this->get(self::CARD)->getContent(), 'Person with guests'));
        $this->get(self::CARD.'/people/nobody')->assertNotFound();
    }

    public function test_the_walk_in_opens_a_practice_code_and_each_other_press_moves_it_on_and_a_second_code_runs_out(): void
    {
        $this->signInTeaching();
        $this->get(self::CARD)->assertOk();

        $this->post(self::CARD.'/walkInCodes')->assertRedirect(self::CARD);
        $html = (string) $this->get(self::CARD)->getContent();
        $this->assertStringContainsString('<span data-mh-walk-in-code="Practice code"></span>', $html);
        $this->assertStringNotContainsString('data-mh-read-again', $html);
        $this->assertMatchesRegularExpression('#<script src="/assets/portal/walkIn\.js\?v=\d+" defer></script>#', $html);
        $this->assertStringContainsString('data-testid="codePanelNewCode">New code</button>', $html);
        $this->assertStringNotContainsString('data-testid="addWalkIn"', $html, 'The open code stands in Add a walk-in\'s place.');

        $this->post(self::CARD.'/walkInCodes')->assertRedirect(self::CARD);
        $this->assertStringContainsString('data-mh-walk-in-code="Practice code"', (string) $this->get(self::CARD)->getContent(), 'New code is open.');

        $this->delete(self::CARD.'/walkInCode')->assertRedirect(self::CARD);
        $html = (string) $this->get(self::CARD)->getContent();
        $this->assertStringNotContainsString('data-testid="codePanel"', $html, 'Closed.');
        $this->assertStringContainsString('data-testid="addWalkIn"', $html);

        $this->post(self::CARD.'/walkInCodes');
        $this->put(self::CARD.'/people/sample/noShow');
        $page = $this->get(self::CARD);
        $page->assertSeeText('A person is paying.');
        $page->assertSeeText('A person is still paying. They won\'t be on this roster if you submit now.');
        $this->assertStringContainsString('data-testid="walkInPaying"', (string) $page->getContent());

        $this->delete(self::CARD.'/people/sample/noShow');
        $page = $this->get(self::CARD);
        $page->assertSeeText('Walk-in Person is on the roster. Check them in.');
        $this->assertStringContainsString('Check in', $this->rowOf((string) $page->getContent(), 'Walk-in Person'));
        $this->assertStringNotContainsString('data-testid="walkInPaying"', (string) $page->getContent());

        $this->post(self::CARD.'/walkInCodes');
        $this->post(self::CARD.'/people/walkIn/checkIn');
        $page = $this->get(self::CARD);
        $page->assertSeeText('The code ran out. Nobody used it.');
        $this->assertStringContainsString('<time', $this->rowOf((string) $page->getContent(), 'Walk-in Person'));
    }

    public function test_start_over_forgets_every_press(): void
    {
        $this->signInTeaching();
        $this->get(self::CARD)->assertOk();
        $this->post(self::CARD.'/people/sample/checkIn');
        $this->post(self::CARD.'/walkInCodes');
        $this->post(self::CARD.'/attendanceSubmission');

        $this->delete(self::CARD)->assertRedirect(self::CARD);

        $html = (string) $this->get(self::CARD)->getContent();
        $this->assertStringContainsString('Check in', $this->rowOf($html, 'Sample Person'));
        $this->assertStringNotContainsString('data-testid="codePanel"', $html);
        $this->assertStringNotContainsString('Attendance submitted', $html);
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

    public function test_each_press_of_the_practice_card_acts_in_place_by_the_real_cards_parts_and_says_what_was_done(): void
    {
        $this->signInTeaching();
        $card = 'http://localhost'.self::CARD;
        $person = self::CARD.'/people/sample';
        $this->get(self::CARD)->assertOk();
        $presses = [
            ['PUT', self::CARD.'/start', [], ShowTeachingCard::TIME, TeachingTime::STARTED],
            ['POST', $person.'/checkIn', [], ShowTeachingCard::ROSTER, 'Sample Person is checked in.'],
            ['PUT', $person.'/completion', [], ShowTeachingCard::ROSTER, 'Sample Person is marked completed.'],
            ['POST', self::CARD.'/scan', [], ShowTeachingCard::SCAN, null],
            ['POST', self::CARD.'/walkInCodes', [], ShowTeachingCard::SCAN, null],
            ['POST', self::CARD.'/attendanceSubmission', [], ShowTeachingCard::WHOLE, 'Attendance submitted'],
        ];
        foreach ($presses as [$method, $address, $fields, $target, $done]) {
            $this->call($method, $address, $fields, [], [], InPlace::pressed($target, $card))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $card);
            $html = (string) $this->get(self::CARD, InPlace::read($target))->assertOk()->getContent();
            InPlace::parts($html, $target);
            if ($done !== null) {
                $this->assertStringContainsString('data-mh-notice data-testid="done">'.$done.'</div>', $html, $address);
            }
        }

        $this->get(self::CARD.'/people/guests')->assertOk();
        $this->call('PATCH', self::CARD.'/people/guests/checkIn', ['late' => '1', 'fromSheet' => '1'], [], [], InPlace::fromModal($card))->assertNoContent();
        $this->assertStringContainsString('data-mh-notice data-testid="done">Person with guests is marked late.</div>', (string) $this->get(self::CARD)->getContent());

        $waiting = self::CARD.'/people/'.PracticeClass::NO_WAIVER;
        $this->post($waiting.'/checkIn');
        $this->get(self::CARD);
        $this->call('PUT', $waiting.'/waiver', [], [], [], InPlace::fromModal($card))->assertNoContent();
        $this->assertStringContainsString('data-mh-notice data-testid="done">Person without a waiver is checked in.</div>', (string) $this->get(self::CARD)->getContent(), 'They signed it says so as Check in does.');
    }

    public function test_the_practice_sheets_guests_steps_come_back_to_the_sheet(): void
    {
        $this->signInTeaching();
        $guests = self::CARD.'/people/guests';
        $this->post($guests.'/checkIn');

        $this->call('PATCH', $guests.'/checkIn', ['guestsPresent' => '1', 'fromSheet' => '1'], [], [], InPlace::fromModal('http://localhost'.self::CARD))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.$guests);
        $sheet = (string) $this->get($guests, ['MH-Modal' => '1'])->assertOk()->getContent();
        $this->assertStringContainsString('<span>Guests here: 1 of 3</span>', $sheet);
        $this->assertSame(2, substr_count($sheet, 'data-mh-step>'));
    }

    public function test_every_practice_route_calls_nothing_beyond_the_page_frames_own_reads(): void
    {
        $this->signInTeaching();
        $this->api = new RoutedApiTransport;
        $this->app->instance(ApiTransport::class, $this->api);
        $frame = ['GET /api/v1/tokens/current', 'GET /api/v1/organization', 'GET /api/v1/people/'.$this->personId, 'GET /api/v1/people/'.$this->personId.'/recoveryCases'];
        $this->api->fallback('GET', '/api/v1/tokens/current', 200, ['teaching' => true] + A::currentToken($this->personId, $this->sessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->fallback('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/recoveryCases', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
        $person = self::CARD.'/people/sample';
        $sent = [
            ['GET', self::CARD], ['GET', self::CARD.'/tour'], ['PUT', self::CARD.'/start'], ['POST', self::CARD.'/scan'], ['GET', $person],
            ['POST', $person.'/checkIn'], ['PATCH', $person.'/checkIn', ['late' => '1']], ['DELETE', $person.'/checkIn'], ['PUT', $person.'/noShow'], ['DELETE', $person.'/noShow'],
            ['PUT', $person.'/completion'], ['DELETE', $person.'/completion'], ['POST', self::CARD.'/people/noWaiver/checkIn'],
            ['POST', self::CARD.'/people/noWaiver/signatureRequests', ['delivery' => 'code']], ['DELETE', self::CARD.'/signingCode'], ['GET', self::CARD.'/people/noWaiver'],
            ['POST', self::CARD.'/people/noWaiver/signatureRequests', ['delivery' => 'email', 'email' => 'typed@example.org', 'fromSheet' => '1']], ['PUT', self::CARD.'/people/noWaiver/waiver'],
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
     * A card with its guided tour's hidden list of steps taken out, so what is drawn can be read alone.
     *
     * @param  string  $html  The card.
     */
    private static function withoutTour(string $html): string
    {
        return (string) preg_replace('#<ol class="mh-tour".*?</ol>#s', '', $html);
    }

    /**
     * The row of one person on a card, as drawn.
     *
     * @param  string  $html  The card.
     * @param  string  $name  The person's name.
     */
    private function rowOf(string $html, string $name): string
    {
        preg_match_all('#<li class="mh-roster__row[^"]*" id="rosterRow-[^"]+" data-testid="rosterRow">.*?</li>#s', $html, $rows);
        foreach ($rows[0] as $row) {
            if (str_contains($row, 'data-testid="rosterRowName">'.$name.'</span>')) {
                return $row;
            }
        }
        $this->fail('No row of '.$name.'.');
    }
}
