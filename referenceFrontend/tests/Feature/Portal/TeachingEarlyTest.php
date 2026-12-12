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
 * works with script off; once confirmed, the meeting is remembered for the person and the next check-ins,
 * scans and Start class at it are sent with `allowEarly` and not asked again, never at the next meeting,
 * another class or for another person; a scan sent as its script sends it is answered in the panel's
 * line with Check in, which sends no code and asks for it again; the plain refusal is drawn as any is. And Classes you teach, which keeps a
 * class closed to its instructors with the line that says so and its roster drawn disabled, but for a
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
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/courses/'.A::id('course'), 404, A::refusal('notFound', 'This was not found.'));
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->sessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/eventWaitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list([$this->entry()]));
        $id = A::id(self::CLASS_WORD);
        $this->api->respond('GET', '/api/v1/events/'.$id, 200, $this->taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0)));
        $this->api->respond('GET', '/api/v1/events/'.$id.'/registrations', 200, A::list([self::registrant('amy', 'Amy Arrived'), self::registrant('bob', 'Bob Early')]));
        $this->api->respond('GET', '/api/v1/events/'.$id.'/checkIns', 200, A::list([]));
    }

    public function test_a_check_in_too_early_opens_the_confirm_box_whose_button_sends_it_again_confirmed_and_the_class_is_then_remembered(): void
    {
        $this->api->respond('POST', $this->checkIns(), 409, A::refusal('tooEarly', self::CHECK_IN_WORDS));
        $this->api->respond('POST', $this->checkIns(), 201, self::checkInResponse('amy', 'Amy Arrived'));
        $this->api->respond('POST', $this->checkIns(), 201, self::checkInResponse('bob', 'Bob Early'));

        $this->from(self::card())->post(self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::card());
        $this->assertSame(['meetingId' => A::id(self::CLASS_WORD.'m0'), 'eventRegistrationId' => A::id('amy')], $this->api->callsTo('POST', $this->checkIns())[0]['body']);

        $page = $this->get(self::card())->assertOk()->assertDontSee('data-testid="rosterRowRefused"', false);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="earlyCheckInBox" data-mh-confirm-action\s+open\s+data-mh-confirm-action-opens\s*>#', $html, 'Drawn open, so with script off it stands in the page, and marked to open as a modal.');
        $this->assertStringContainsString(e(self::CHECK_IN_WORDS), $html);
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="'.preg_quote(self::person('amy'), '#').'/checkIn" data-mh-target="'.ShowTeachingCard::ROSTER.'" >.*?name="allowEarly" value="1".*?name="idempotencyKey" value="[0-9a-f]{32}".*?<button type="submit" class="btn btn-primary">Check in</button>#s', $html);
        $this->assertDoesNotMatchRegularExpression('#name="idempotencyKey" value="'.str_repeat('a', 32).'"#', $html, 'The confirmed press is a new one, with a key of its own.');

        $this->from(self::card())->post(self::person('amy').'/checkIn', ['allowEarly' => '1', 'idempotencyKey' => str_repeat('b', 32)])->assertRedirect(self::card());
        $this->from(self::card())->post(self::person('bob').'/checkIn', ['idempotencyKey' => str_repeat('c', 32)])->assertRedirect(self::card());

        $calls = $this->api->callsTo('POST', $this->checkIns());
        $this->assertSame(['meetingId' => A::id(self::CLASS_WORD.'m0'), 'eventRegistrationId' => A::id('amy'), 'allowEarly' => true], $calls[1]['body']);
        $this->assertSame(['meetingId' => A::id(self::CLASS_WORD.'m0'), 'eventRegistrationId' => A::id('bob'), 'allowEarly' => true], $calls[2]['body'], 'The next person is not asked again.');
        $this->get(self::card())->assertOk()->assertDontSee('data-testid="earlyCheckIn"', false);
    }

    public function test_a_check_in_too_early_in_place_draws_its_confirm_box_in_the_place_the_check_in_redraws_naming_the_same_parts(): void
    {
        $this->api->respond('POST', $this->checkIns(), 409, A::refusal('tooEarly', self::CHECK_IN_WORDS));

        $this->call('POST', self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowTeachingCard::ROSTER, self::card()))
            ->assertRedirect(self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::ROSTER))->assertOk()->getContent();

        $early = InPlace::parts($html, ShowTeachingCard::ROSTER)['cardEarly'];
        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="earlyCheckInBox"[^>]*\sdata-mh-confirm-action-opens#', $early, 'The box stands in the part, marked to open in the dialog once it is drawn.');
        $this->assertMatchesRegularExpression('#action="'.preg_quote(self::person('amy'), '#').'/checkIn" data-mh-target="'.ShowTeachingCard::ROSTER.'">#', $early);
        $this->assertStringNotContainsString('data-testid="rosterRowRefused"', $html, 'The box says it, in place of the row.');
    }

    public function test_a_scan_too_early_sent_as_the_script_sends_it_answers_in_the_panels_line_with_check_in_and_the_next_scans_are_sent_confirmed(): void
    {
        $this->api->respond('POST', $this->checkIns(), 409, A::refusal('tooEarly', self::CHECK_IN_WORDS));
        $this->api->respond('POST', $this->checkIns(), 201, self::checkInResponse('amy', 'Amy Arrived'));

        // As public/assets/portal/scan.js sends it: the hidden form by fetch, asking for a page, the redirect followed.
        $page = $this->followingRedirects()->post(self::card().'/scan', ['credential' => 'scanned-code-text'], ['Accept' => 'text/html'])->assertOk();
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<p class="mh-scan__answer mh-scan__answer--warning" role="status" data-testid="scanPanelAnswer">.*?'.preg_quote(e(self::CHECK_IN_WORDS), '#').'<span class="d-block mt-2"><button type="submit" class="btn btn-primary" form="scanEarly" data-testid="scanEarly">Check in</button></span></p>#s', $html, 'The line the script takes holds the words and Check in.');
        $this->assertMatchesRegularExpression('#<form method="post" action="'.preg_quote(self::card(), '#').'/scan" id="scanEarly" hidden data-mh-target="'.ShowTeachingCard::SCAN.'">.*?name="allowEarly" value="1"#s', $html);
        $this->assertStringNotContainsString('data-testid="earlyCheckIn"', $html);
        $this->assertStringNotContainsString('data-testid="scanRefused"', $html, 'The script takes it as this card.');
        $this->assertStringNotContainsString('scanned-code-text', $html);

        $this->post(self::card().'/scan', ['allowEarly' => '1'])->assertRedirect(self::card());
        $this->assertCount(1, $this->api->callsTo('POST', $this->checkIns()), 'Check in confirms the meeting and sends nothing.');
        $this->get(self::card())->assertOk()->assertSeeText('Scan the code again to check them in.');

        $this->post(self::card().'/scan', ['credential' => 'next-code-text'])->assertRedirect(self::card());
        $this->assertSame(['meetingId' => A::id(self::CLASS_WORD.'m0'), 'credential' => 'next-code-text', 'allowEarly' => true], $this->api->callsTo('POST', $this->checkIns())[1]['body']);
    }

    public function test_a_confirmation_at_one_meeting_is_never_sent_for_the_next_nor_for_another_class(): void
    {
        $next = self::card(self::CLASS_WORD.'m1');
        $nextStart = '/api/v1/eventMeetings/'.A::id(self::CLASS_WORD.'m1').'/timeEntries/'.$this->personId.'/start';
        $this->api->respond('POST', $this->checkIns(), 201, self::checkInResponse('amy', 'Amy Arrived'));
        $this->api->respond('POST', '/api/v1/eventMeetings/'.A::id(self::CLASS_WORD.'m0').'/timeEntries/'.$this->personId.'/start', 200, $this->entry('11:58'));
        $this->api->respond('POST', $nextStart, 409, A::refusal('tooEarly', 'This class starts Friday, December 11 at 6:00 pm. Start it anyway?'));
        $other = '/api/v1/events/'.A::id('otherClass').'/checkIns';
        $this->api->respond('POST', $other, 409, A::refusal('tooEarly', self::CHECK_IN_WORDS));

        $this->from(self::card())->post(self::person('amy').'/checkIn', ['allowEarly' => '1', 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::card());
        $this->from(self::card())->put(self::card().'/start')->assertRedirect(self::card());
        $this->assertSame(['allowEarly' => true], $this->api->callsTo('POST', '/api/v1/eventMeetings/'.A::id(self::CLASS_WORD.'m0').'/timeEntries/'.$this->personId.'/start')[0]['body'], 'Remembered at the meeting it was confirmed at.');

        $this->from($next)->post($next.'/registrations/'.A::id('bob').'/checkIn', ['idempotencyKey' => str_repeat('b', 32)])->assertRedirect($next);
        $this->from($next)->put($next.'/start')->assertRedirect($next);
        $this->assertSame(['meetingId' => A::id(self::CLASS_WORD.'m1'), 'eventRegistrationId' => A::id('bob')], $this->api->callsTo('POST', $this->checkIns())[1]['body'], 'The next meeting is asked again.');
        $this->assertSame([], $this->api->callsTo('POST', $nextStart)[0]['body']);

        $otherCard = 'http://localhost/portal/teaching/'.A::id('otherClass').'/meetings/'.A::id('otherClassm0');
        $this->from($otherCard)->post($otherCard.'/registrations/'.A::id('cat').'/checkIn', ['idempotencyKey' => str_repeat('c', 32)])->assertRedirect($otherCard);
        $this->assertArrayNotHasKey('allowEarly', (array) $this->api->callsTo('POST', $other)[0]['body'], 'Another class is asked.');
    }

    public function test_a_second_person_on_the_same_browser_is_asked(): void
    {
        $this->withSession(['earlyCheckIns' => [A::id('someoneElse').'/'.A::id(self::CLASS_WORD.'m0')]]);
        $this->api->respond('POST', $this->checkIns(), 409, A::refusal('tooEarly', self::CHECK_IN_WORDS));

        $this->from(self::card())->post(self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::card());

        $this->assertArrayNotHasKey('allowEarly', (array) $this->api->callsTo('POST', $this->checkIns())[0]['body'], 'Another person\'s confirmation is not theirs.');
        $this->get(self::card())->assertOk()->assertSee('data-testid="earlyCheckIn"', false);
    }

    public function test_start_class_too_early_opens_the_box_with_start_class_and_its_confirmed_press_is_remembered_for_the_check_ins(): void
    {
        $start = '/api/v1/eventMeetings/'.A::id(self::CLASS_WORD.'m0').'/timeEntries/'.$this->personId.'/start';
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
        $this->from(self::card())->post(self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::card());
        $this->assertTrue($this->api->callsTo('POST', $this->checkIns())[0]['body']['allowEarly'] ?? false);
    }

    public function test_where_an_early_one_is_refused_outright_the_plain_refusal_is_shown_as_any_is(): void
    {
        $this->api->respond('POST', $this->checkIns(), 422, A::refusal('registrationNotValid', 'You can\'t check people in until 5:00 pm on Friday, December 4.'));

        $this->from(self::card())->post(self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::card());

        $this->get(self::card())->assertOk()->assertSee('data-testid="rosterRowRefused"', false)->assertDontSee('data-testid="earlyCheckIn"', false)
            ->assertSeeText('You can\'t check people in until 5:00 pm on Friday, December 4.');
    }

    public function test_the_list_keeps_a_class_closed_to_its_instructors_with_its_line_and_its_roster_disabled(): void
    {
        $ended = $this->now->modify('-4 days')->setTime(18, 0);
        $closed = $this->taught('closedClass', 'Closed class', $ended, ['teachingClosedAt' => $ended->modify('+3 days')->setTime(20, 0)->format(C::MOMENT)]);
        $closed['yours']['mayTakeAttendance'] = false;
        $closed['yours']['maySubmitAttendance'] = false;
        $this->api->respond('GET', '/api/v1/events', 200, A::list([$closed]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));

        $page = $this->get('/portal/classes')->assertOk();

        $page->assertSeeTextInOrder(['Closed class', 'This class closed 3 days after it ended. Ask an admin to submit its attendance.', 'Roster']);
        $page->assertSee('data-testid="teachingRosterDisabled"', false)->assertSee('aria-disabled="true"', false);
        $page->assertDontSee('href="http://localhost/portal/teaching/'.A::id('closedClass').'"', false);
    }

    public function test_a_person_who_may_still_take_the_attendance_by_a_role_gets_the_roster_and_no_closing_line(): void
    {
        $ended = $this->now->modify('-4 days')->setTime(18, 0);
        $closed = $this->taught('closedClass', 'Closed class', $ended, ['teachingClosedAt' => $ended->modify('+3 days')->setTime(20, 0)->format(C::MOMENT)]);
        $this->api->respond('GET', '/api/v1/events', 200, A::list([$closed]));
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));

        $page = $this->get('/portal/classes')->assertOk();

        $page->assertSeeText('Closed class')->assertDontSeeText('This class closed')->assertDontSee('data-testid="teachingRosterDisabled"', false);
        $page->assertSee('href="http://localhost/portal/teaching/'.A::id('closedClass').'"', false);
    }

    /**
     * A class the person teaches, as listEvents and readEvent answer it to them.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  \DateTimeImmutable  $starts  When its meeting starts.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function taught(string $word, string $title, \DateTimeImmutable $starts, array $fields = []): array
    {
        return ['etag' => '"r6d561c7278942078c659217badefff1f"', ...C::event($word, $title, $starts, [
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
            'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShowMeetingIds' => [],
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
            'etag' => '"r598fc6eb7e830fe1cc37083747699e6b"', 'meetingId' => A::id(self::CLASS_WORD.'m0'), 'eventRegistrationId' => A::id($word), 'person' => ['id' => A::id($word.'P'), 'etag' => '"r99fa3711dfc0e83e6a98eff172263f04"', 'name' => $name],
            'guestCount' => 0, 'guestsPresent' => 0, 'arrivedAt' => $at, 'checkedInAt' => $at, 'toSign' => [], 'late' => false, 'leftEarly' => false, 'credentialType' => null,
        ];
    }

    /**
     * The person's time entry at the meeting, so the card offers Start class until it is pressed.
     *
     * @param  ?string  $started  When they started, as a time of today; null for not recorded.
     * @return array<string, mixed>
     */
    private function entry(?string $started = null): array
    {
        return [
            'etag' => '"r6831f9bb498a9fb2f12cbc5235130b46"',
            'eventId' => A::id(self::CLASS_WORD), 'meetingId' => A::id(self::CLASS_WORD.'m0'), 'instructor' => ['id' => $this->personId, 'etag' => '"rc4c254e34c9ed71a449e82a043c0f660"', 'name' => 'Sample Member'],
            'scheduledStartsAt' => $this->now->setTime(18, 0)->format(C::MOMENT), 'scheduledEndsAt' => $this->now->setTime(20, 0)->format(C::MOMENT),
            'startedAt' => $started === null ? null : $this->now->setTimeFromTimeString($started)->format(C::MOMENT), 'stoppedAt' => null, 'correction' => null,
        ];
    }

    /**
     * The API's path for checking a person in to the class.
     */
    private function checkIns(): string
    {
        return '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns';
    }

    /**
     * The roster's address at a meeting of the class.
     *
     * @param  string  $meetingWord  The meeting's word.
     */
    private static function card(string $meetingWord = self::CLASS_WORD.'m0'): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id($meetingWord);
    }

    /**
     * The address of one person's forms on the roster, at the class's meeting.
     *
     * @param  string  $word  The registration's word.
     */
    private static function person(string $word): string
    {
        return self::card().'/registrations/'.A::id($word);
    }
}
