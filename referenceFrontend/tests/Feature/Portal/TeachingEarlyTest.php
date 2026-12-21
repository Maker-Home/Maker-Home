<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * A check-in, a scan and Start class too early, on the teacher card (docs/design.md EVT-9, INS-2), with
 * the client faked: an answer `tooEarly` draws the kit's confirm box open, marked for the script to show as
 * a modal, with the server's words and one button whose form sends the same press with `allowEarly`, so it
 * works with script off; once confirmed, the class is remembered for the person and the next check-ins,
 * scans and Start class at it are sent with `allowEarly` and not asked again, never at another class or
 * for another person; a scan sent as its script sends it is answered in the panel's
 * line with Check in, which sends no code and asks for it again; the plain refusal is drawn as any is. And Classes you teach, which keeps a
 * class closed to its instructors with the line that says so and a link to its card, the line left out for a
 * person who may still take its attendance by a role (EVT-11).
 */
final class TeachingEarlyTest extends PortalTestCase
{
    /** The class the tests open. */
    private const string CLASS_WORD = 'woodClass';

    /** The words the server gives a check-in too early. */
    private const string CHECK_IN_WORDS = 'This class starts Friday, December 4 at 6:00 pm. Check in anyway?';

    /** Now, for every test: noon of today. */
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
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->signInSessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list([$this->entry()]));
        $id = A::id(self::CLASS_WORD);
        $this->api->respond('GET', '/api/v1/sessions/'.$id, 200, $this->taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0)));
        $this->api->respond('GET', '/api/v1/sessions/'.$id.'/registrations', 200, A::list([self::registrant('amy', 'Amy Arrived'), self::registrant('bob', 'Bob Early')]));
        $this->api->respond('GET', '/api/v1/sessions/'.$id.'/checkIns', 200, A::list([]));
    }

    public function test_a_check_in_too_early_opens_the_confirm_box_whose_button_sends_it_again_confirmed_and_the_class_is_then_remembered(): void
    {
        $this->api->respond('POST', $this->checkIns(), 409, A::refusal('tooEarly', self::CHECK_IN_WORDS));
        $this->api->respond('POST', $this->checkIns(), 201, self::checkInResponse('amy', 'Amy Arrived'));
        $this->api->respond('POST', $this->checkIns(), 201, self::checkInResponse('bob', 'Bob Early'));

        $this->from(self::card())->post(self::person('amy').'/check-in', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::card());
        $this->assertSame(['registrationId' => A::id('amy')], $this->api->callsTo('POST', $this->checkIns())[0]['body']);

        $page = $this->get(self::card())->assertOk()->assertDontSee('data-testid="rosterRowRefused"', false);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="earlyCheckInBox" data-mh-confirm-action\s+open\s+data-mh-confirm-action-opens\s*>#', $html, 'Drawn open, so with script off it stands in the page, and marked to open as a modal.');
        $this->assertStringContainsString(e(self::CHECK_IN_WORDS), $html);
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="'.preg_quote(self::person('amy'), '#').'/check-in" data-mh-target="'.ShowTeachingCard::ROSTER.'" >.*?name="allowEarly" value="1".*?name="idempotencyKey" value="[0-9a-f]{32}".*?<button type="submit" class="btn btn-primary">Check in anyway</button>#s', $html);
        $this->assertDoesNotMatchRegularExpression('#name="idempotencyKey" value="'.str_repeat('a', 32).'"#', $html, 'The confirmed press is a new one, with a key of its own.');

        $this->from(self::card())->post(self::person('amy').'/check-in', ['allowEarly' => '1', 'idempotencyKey' => str_repeat('b', 32)])->assertRedirect(self::card());
        $this->from(self::card())->post(self::person('bob').'/check-in', ['idempotencyKey' => str_repeat('c', 32)])->assertRedirect(self::card());

        $calls = $this->api->callsTo('POST', $this->checkIns());
        $this->assertSame(['registrationId' => A::id('amy'), 'allowEarly' => true], $calls[1]['body']);
        $this->assertSame(['registrationId' => A::id('bob'), 'allowEarly' => true], $calls[2]['body'], 'The next person is not asked again.');
        $this->get(self::card())->assertOk()->assertDontSee('data-testid="earlyCheckIn"', false);
    }

    public function test_a_check_in_too_early_from_the_sheet_is_asked_there_as_the_kits_confirm_and_not_drawn_as_a_refusal(): void
    {
        $this->api->respond('POST', $this->checkIns(), 409, A::refusal('tooEarly', self::CHECK_IN_WORDS));

        $this->from(self::person('amy'))->post(self::person('amy').'/check-in', ['idempotencyKey' => str_repeat('a', 32), 'fromSheet' => '1'])->assertRedirect(self::person('amy'));
        $html = (string) $this->get(self::person('amy'))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="rosterSheetRefused"', $html, 'The question is asked, not drawn as an error.');
        $this->assertMatchesRegularExpression('#data-testid="rosterSheetCheckInEarly">\s*<details class="mh-confirm-action" id="rosterSheetCheckInEarly" data-mh-confirm-action\s+open\s*>#', $html);
        $this->assertMatchesRegularExpression('#'.preg_quote(e(self::CHECK_IN_WORDS), '#').'.*?<form class="mh-modal__form" method="post" action="'.preg_quote(self::person('amy'), '#').'/check-in">.*?name="allowEarly" value="1".*?name="idempotencyKey" value="[0-9a-f]{32}".*?name="fromSheet" value="1".*?>Cancel</a>.*?<button type="submit" class="btn btn-primary">Check in anyway</button>#s', $html);
    }

    public function test_a_check_in_too_early_in_place_draws_its_confirm_box_in_the_place_the_check_in_redraws_naming_the_same_parts(): void
    {
        $this->api->respond('POST', $this->checkIns(), 409, A::refusal('tooEarly', self::CHECK_IN_WORDS));

        $this->call('POST', self::person('amy').'/check-in', ['idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowTeachingCard::ROSTER, self::card()))
            ->assertRedirect(self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::ROSTER))->assertOk()->getContent();

        $early = InPlace::parts($html, ShowTeachingCard::ROSTER)['cardEarly'];
        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="earlyCheckInBox"[^>]*\sdata-mh-confirm-action-opens#', $early, 'The box stands in the part, marked to open in the dialog once it is drawn.');
        $this->assertMatchesRegularExpression('#action="'.preg_quote(self::person('amy'), '#').'/check-in" data-mh-target="'.ShowTeachingCard::ROSTER.'">#', $early);
        $this->assertStringNotContainsString('data-testid="rosterRowRefused"', $html, 'The box says it, in place of the row.');
    }

    public function test_a_scan_too_early_sent_as_the_script_sends_it_answers_in_the_panels_line_with_check_in_and_the_next_scans_are_sent_confirmed(): void
    {
        $this->api->respond('POST', $this->checkIns(), 409, A::refusal('tooEarly', self::CHECK_IN_WORDS));
        $this->api->respond('POST', $this->checkIns(), 201, self::checkInResponse('amy', 'Amy Arrived'));

        // As the modal sends the scan page's hidden form: by fetch, asking for a page, the redirect followed.
        $page = $this->followingRedirects()->post(self::card().'/scan', ['credential' => 'scanned-code-text'], ['Accept' => 'text/html'])->assertOk();
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<p class="mh-scan__answer mh-scan__answer--warning" role="status" data-testid="scanPanelAnswer">.*?'.preg_quote(e(self::CHECK_IN_WORDS), '#').'<span class="d-block mt-2"><button type="submit" class="btn btn-primary" form="scanEarly" data-testid="scanEarly">Check in</button></span></p>#s', $html, 'The line the script takes holds the words and Check in.');
        $this->assertMatchesRegularExpression('#<form method="post" action="'.preg_quote(self::card(), '#').'/scan" id="scanEarly" hidden>.*?name="allowEarly" value="1"#s', $html);
        $this->assertStringNotContainsString('data-testid="earlyCheckIn"', $html);
        $this->assertStringNotContainsString('data-mh-modal-refusal', $html, 'The answer line says it, not a refusal.');
        $this->assertStringNotContainsString('scanned-code-text', $html);

        $this->post(self::card().'/scan', ['allowEarly' => '1'])->assertRedirect(self::card().'/scan');
        $this->assertCount(1, $this->api->callsTo('POST', $this->checkIns()), 'Check in confirms the class and sends nothing.');
        $this->get(self::card().'/scan')->assertOk()->assertSeeText('Scan the code again to check them in.');

        $this->post(self::card().'/scan', ['credential' => 'next-code-text'])->assertRedirect(self::card().'/scan');
        $this->assertSame(['credential' => 'next-code-text', 'allowEarly' => true], $this->api->callsTo('POST', $this->checkIns())[1]['body']);
    }

    public function test_a_confirmation_for_one_class_is_never_sent_for_another_class(): void
    {
        $start = '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/timeEntries/'.$this->personId.'/start';
        $this->api->respond('POST', $this->checkIns(), 201, self::checkInResponse('amy', 'Amy Arrived'));
        $this->api->respond('POST', $start, 200, $this->entry('11:58'));
        $other = '/api/v1/sessions/'.A::id('otherClass').'/checkIns';
        $this->api->respond('POST', $other, 409, A::refusal('tooEarly', self::CHECK_IN_WORDS));

        $this->from(self::card())->post(self::person('amy').'/check-in', ['allowEarly' => '1', 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::card());
        $this->from(self::card())->put(self::card().'/start')->assertRedirect(self::card());
        $this->assertSame(['allowEarly' => true], $this->api->callsTo('POST', $start)[0]['body'], 'Remembered at the class it was confirmed at.');

        $otherCard = 'http://localhost/portal/teaching/'.A::id('otherClass');
        $this->from($otherCard)->post($otherCard.'/registrations/'.A::id('cat').'/check-in', ['idempotencyKey' => str_repeat('c', 32)])->assertRedirect($otherCard);
        $this->assertArrayNotHasKey('allowEarly', (array) $this->api->callsTo('POST', $other)[0]['body'], 'Another class is asked.');
    }

    public function test_a_second_person_on_the_same_browser_is_asked(): void
    {
        $this->withSession(['earlyCheckIns' => [A::id('someoneElse').'/'.A::id(self::CLASS_WORD)]]);
        $this->api->respond('POST', $this->checkIns(), 409, A::refusal('tooEarly', self::CHECK_IN_WORDS));

        $this->from(self::card())->post(self::person('amy').'/check-in', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::card());

        $this->assertArrayNotHasKey('allowEarly', (array) $this->api->callsTo('POST', $this->checkIns())[0]['body'], 'Another person\'s confirmation is not theirs.');
        $this->get(self::card())->assertOk()->assertSee('data-testid="earlyCheckIn"', false);
    }

    public function test_start_class_too_early_opens_the_box_with_start_class_and_its_confirmed_press_is_remembered_for_the_check_ins(): void
    {
        $start = '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/timeEntries/'.$this->personId.'/start';
        $this->api->respond('POST', $start, 409, A::refusal('tooEarly', 'This class starts Friday, December 4 at 6:00 pm. Start it anyway?'));
        $this->api->respond('POST', $start, 200, $this->entry('11:58'));
        $this->api->respond('POST', $this->checkIns(), 201, self::checkInResponse('amy', 'Amy Arrived'));

        $this->from(self::card())->put(self::card().'/start')->assertRedirect(self::card());
        $this->assertSame([], $this->api->callsTo('POST', $start)[0]['body']);
        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $this->assertStringContainsString('Start it anyway?', $html);
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="'.preg_quote(self::card(), '#').'/start" data-mh-target="'.ShowTeachingCard::TIME.'" >.*?name="_method" value="PUT".*?name="allowEarly" value="1".*?<button type="submit" class="btn btn-primary">Start class</button>#s', $html);

        $this->from(self::card())->put(self::card().'/start', ['allowEarly' => '1'])->assertRedirect(self::card());
        $this->assertSame(['allowEarly' => true], $this->api->callsTo('POST', $start)[1]['body']);
        $this->from(self::card())->post(self::person('amy').'/check-in', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::card());
        $this->assertTrue($this->api->callsTo('POST', $this->checkIns())[0]['body']['allowEarly'] ?? false);
    }

    public function test_where_an_early_one_is_refused_outright_the_plain_refusal_is_shown_as_any_is(): void
    {
        $this->api->respond('POST', $this->checkIns(), 422, A::refusal('registrationNotValid', 'You can\'t check people in until 5:00 pm on Friday, December 4.'));

        $this->from(self::card())->post(self::person('amy').'/check-in', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::card());

        $this->get(self::card())->assertOk()->assertSee('data-testid="rosterRowRefused"', false)->assertDontSee('data-testid="earlyCheckIn"', false)
            ->assertSeeText('You can\'t check people in until 5:00 pm on Friday, December 4.');
    }

    public function test_the_list_keeps_a_class_closed_to_its_instructors_with_its_line_and_a_link_to_its_card(): void
    {
        $ended = $this->now->modify('-4 days')->setTime(18, 0);
        $closed = $this->taught('closedClass', 'Closed class', $ended, ['teachingClosedAt' => $ended->modify('+3 days')->setTime(20, 0)->format(C::MOMENT)]);
        $closed['yours']['mayTakeAttendance'] = false;
        $closed['yours']['maySubmitAttendance'] = false;
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([$closed]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));

        $page = $this->get('/portal/teaching')->assertOk();

        $page->assertSeeTextInOrder(['Closed class', 'This class closed 3 days after it ended. Ask an admin to submit its attendance.']);
        $page->assertSee('<a class="list-group-item list-group-item-action" href="http://localhost/portal/teaching/'.A::id('closedClass').'" data-testid="teachingSessionClosed">', false);
    }

    public function test_a_person_who_may_still_take_the_attendance_by_a_role_gets_the_roster_and_no_closing_line(): void
    {
        $ended = $this->now->modify('-4 days')->setTime(18, 0);
        $closed = $this->taught('closedClass', 'Closed class', $ended, ['teachingClosedAt' => $ended->modify('+3 days')->setTime(20, 0)->format(C::MOMENT)]);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([$closed]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));

        $page = $this->get('/portal/teaching')->assertOk();

        $page->assertSeeText('Closed class')->assertDontSeeText('This class closed');
        $page->assertSee('href="http://localhost/portal/teaching/'.A::id('closedClass').'"', false);
    }

    /**
     * A class the person teaches, as listSessions and readSession answer it to them.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  \DateTimeImmutable  $starts  When it starts.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function taught(string $word, string $title, \DateTimeImmutable $starts, array $fields = []): array
    {
        return ['etag' => '"r6d561c7278942078c659217badefff1f"', ...C::session($word, $title, $starts, [
            'etag' => '"rc1a104d1dc263dbd6ae2a8a8906257ca"',
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true],
            'instructors' => [['id' => $this->personId, 'etag' => '"rc4c254e34c9ed71a449e82a043c0f660"', 'name' => 'Sample Member', 'photoUrl' => null]],
            'registeredCount' => 2,
        ]), ...$fields];
    }

    /**
     * A registration as the roster lists it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  The person's name.
     * @return array<string, mixed>
     */
    private static function registrant(string $word, string $name): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r342469b3caebf62a244531d55948d502"', 'person' => ['id' => A::id($word.'P'), 'etag' => '"r99fa3711dfc0e83e6a98eff172263f04"', 'name' => $name], 'state' => 'confirmed', 'toSign' => [], 'guestCount' => 0,
            'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false,
        ];
    }

    /**
     * A check-in as checking in answers it.
     *
     * @param  string  $word  Its registration's word.
     * @param  string  $name  The person's name.
     * @return array<string, mixed>
     */
    private static function checkInResponse(string $word, string $name): array
    {
        $at = CarbonImmutable::now('UTC')->format(C::MOMENT);

        return [
            'id' => A::id($word.'C'),
            'etag' => '"r598fc6eb7e830fe1cc37083747699e6b"', 'registrationId' => A::id($word), 'person' => ['id' => A::id($word.'P'), 'etag' => '"r99fa3711dfc0e83e6a98eff172263f04"', 'name' => $name],
            'guestCount' => 0, 'guestsPresent' => 0, 'arrivedAt' => $at, 'checkedInAt' => $at, 'toSign' => [], 'late' => false, 'leftEarly' => false, 'credentialType' => null,
        ];
    }

    /**
     * The person's time entry, so the card offers Start class until it is pressed.
     *
     * @param  ?string  $started  When they started, as a time of today; null for not recorded.
     * @return array<string, mixed>
     */
    private function entry(?string $started = null): array
    {
        return [
            'etag' => '"r6831f9bb498a9fb2f12cbc5235130b46"',
            'sessionId' => A::id(self::CLASS_WORD), 'instructor' => ['id' => $this->personId, 'etag' => '"rc4c254e34c9ed71a449e82a043c0f660"', 'name' => 'Sample Member'],
            'scheduledStartsAt' => $this->now->setTime(18, 0)->format(C::MOMENT), 'scheduledEndsAt' => $this->now->setTime(20, 0)->format(C::MOMENT),
            'startedAt' => $started === null ? null : $this->now->setTimeFromTimeString($started)->format(C::MOMENT), 'stoppedAt' => null, 'correction' => null,
        ];
    }

    /**
     * The API's path for checking a person in to the class.
     */
    private function checkIns(): string
    {
        return '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkIns';
    }

    /**
     * The roster's address.
     */
    private static function card(): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD);
    }

    /**
     * The address of one person's forms on the roster.
     *
     * @param  string  $word  The registration's word.
     */
    private static function person(string $word): string
    {
        return self::card().'/registrations/'.A::id($word);
    }
}
