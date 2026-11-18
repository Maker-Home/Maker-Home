<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\Admin\Reauthentications;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * Teaching on the member's side (docs/design.md POR-12, EVT-9, EVT-10, EVT-11), with the client faked:
 * the menu's entry where the person teaches and not otherwise; the list of classes, today's first, and
 * with none; a class's roster with its facts and each state of a row; each mark's call and where it comes
 * back to; the choice of meeting; a refusal shown; Submit attendance and where it goes; the lead to the
 * second factor; the photo's address; the card on the home; and the three words of My registrations.
 */
final class TeachingTest extends PortalTestCase
{
    /** The class most tests open. */
    private const string CLASS_WORD = 'woodClass';

    /** Now, for every test: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/eventWaitlistEntries', 200, A::list([]));
    }

    /**
     * Sign a person in, whose read of who is calling says whether they teach and whether their second
     * factor is live.
     *
     * @param  bool  $teaching  Whether they teach a class that counts now.
     * @param  bool  $live  Whether their second factor is live.
     */
    private function signInTeaching(bool $teaching = true, bool $live = true): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->answer('GET', '/api/v1/tokens/current', 200, ['teaching' => $teaching, 'rolePowersLive' => $live] + A::currentToken($this->personId, $this->sessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * A class the person teaches, as listEvents and readEvent answer it to them.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  \DateTimeImmutable  $starts  When its first meeting starts.
     * @param  int  $meetings  How many meetings, a week apart.
     * @param  bool  $mayTake  Whether the server lets the person take its attendance.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function taught(string $word, string $title, \DateTimeImmutable $starts, int $meetings = 1, bool $mayTake = true, array $fields = []): array
    {
        $event = C::event($word, $title, $starts, [
            'priceFor' => 'member',
            'yours' => ['registrationId' => null, 'registrationState' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => null, 'paymentUnderWay' => false, 'fullRefundUntil' => null, 'mayCancel' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayTakeAttendance' => $mayTake, 'restsOn' => [], 'heldUp' => []],
            'instructors' => [['id' => A::id('signedIn'), 'name' => 'Sample Member', 'hasPhoto' => false]],
        ], $meetings);
        if ($mayTake) {
            $event['registeredCount'] = 8;
            foreach ($event['meetings'] as $at => $meeting) {
                $event['meetings'][$at] = [...$meeting, 'checkedInCount' => 5, 'noShowCount' => 1];
            }
        }

        return [...$event, ...$fields];
    }

    /**
     * A registration as the roster lists it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  The person's name.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function registrant(string $word, string $name, array $fields = []): array
    {
        return [
            'id' => A::id($word), 'person' => ['id' => A::id($word.'P'), 'name' => $name], 'state' => 'confirmed', 'waiverCurrent' => true, 'guestCount' => 0,
            'hasPhoto' => false, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'earnedCertifications' => [], 'noShowMeetingIds' => [], 'identityCheck' => null, ...$fields,
        ];
    }

    /**
     * A check-in as the roster's meeting lists it.
     *
     * @param  string  $registrationWord  Its registration's word.
     * @param  string  $name  The person's name.
     * @param  string  $meetingId  The meeting.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function checkIn(string $registrationWord, string $name, string $meetingId, array $fields = []): array
    {
        $at = CarbonImmutable::now('UTC')->setTime(11, 2)->format(C::MOMENT);

        return [
            'id' => A::id($registrationWord.'C'), 'meetingId' => $meetingId, 'eventRegistrationId' => A::id($registrationWord), 'person' => ['id' => A::id($registrationWord.'P'), 'name' => $name],
            'guestCount' => 0, 'guestsPresent' => 0, 'arrivedAt' => $at, 'checkedInAt' => $at, 'waiverCurrent' => true, 'late' => false, 'leftEarly' => false, 'credentialType' => null, ...$fields,
        ];
    }

    /**
     * Script the class's roster: the class, its registrations and its check-ins at the meeting.
     *
     * @param  array<string, mixed>  $event  The class.
     * @param  list<array<string, mixed>>  $registrants  Its registrations.
     * @param  list<array<string, mixed>>  $checkIns  Its check-ins at the meeting.
     */
    private function scriptRoster(array $event, array $registrants, array $checkIns = []): void
    {
        $id = (string) $event['id'];
        $this->api->answer('GET', '/api/v1/events/'.$id, 200, $event);
        $this->api->answer('GET', '/api/v1/events/'.$id.'/registrations', 200, A::list($registrants));
        $this->api->answer('GET', '/api/v1/events/'.$id.'/checkIns', 200, A::list($checkIns));
    }

    /**
     * The class most tests open: one meeting, this evening.
     *
     * @return array<string, mixed>
     */
    private function tonight(): array
    {
        return self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0));
    }

    /**
     * The roster's address at the class's meeting.
     */
    private static function card(): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id(self::CLASS_WORD.'m0');
    }

    /**
     * The address of one person's forms on the roster, at the class's meeting.
     *
     * @param  string  $registrationWord  The registration's word.
     */
    private static function person(string $registrationWord): string
    {
        return self::card().'/registrations/'.A::id($registrationWord);
    }

    public function test_the_menu_does_not_offer_teaching_to_a_person_who_does_not_teach(): void
    {
        $this->signInTeaching(false);

        $this->assertStringNotContainsString('<span class="nav-link-title">Teaching</span>', self::barOf($this->get('/portal')));
    }

    public function test_the_menu_offers_teaching_to_a_person_who_teaches(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $page = $this->get('/portal/teaching');

        self::assertPortalPage($page);
        $this->assertStringContainsString('<span class="nav-link-title">Teaching</span>', self::barOf($page));
    }

    public function test_the_list_shows_todays_class_first_then_by_the_next_meeting_and_keeps_a_class_over_until_its_attendance_is_submitted(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([
            self::taught('overOpen', 'Past class to submit', $this->now->modify('-3 days')->setTime(18, 0)),
            self::taught('overDone', 'Past class submitted', $this->now->modify('-4 days')->setTime(18, 0), 1, false),
        ]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([
            self::taught('nextWeek', 'Laser cutting', $this->now->modify('+6 days')->setTime(18, 0)),
            $this->tonight(),
            self::taught('elsewhere', 'Taught elsewhere', $this->now->modify('+2 days'), 1, false, ['registration' => 'elsewhere']),
        ]));

        $page = $this->get('/portal/teaching');

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder(['Woodshop basics', $this->now->format('D j F').', 6:00 pm · Area one', '8 registered, 5 checked in', 'Laser cutting', 'Past class to submit']);
        $page->assertDontSeeText('Past class submitted')->assertDontSeeText('Taught elsewhere');
        $page->assertSee('href="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'"', false);
        $calls = $this->api->callsTo('GET', '/api/v1/events');
        $this->assertCount(2, $calls);
        $this->assertSame(A::id('signedIn'), $calls[0]['query']['instructorId']);
        $this->assertSame([$this->now->modify('-92 days')->format('Y-m-d'), $this->now->modify('-1 day')->format('Y-m-d')], [$calls[0]['query']['from'], $calls[0]['query']['until']]);
        $this->assertSame([$this->now->format('Y-m-d'), $this->now->modify('+92 days')->format('Y-m-d')], [$calls[1]['query']['from'], $calls[1]['query']['until']]);
    }

    public function test_with_no_class_the_list_says_so(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));

        $this->get('/portal/teaching')->assertOk()->assertSee('data-testid="nothingToTeach"', false)->assertSeeText('No classes to teach');
    }

    public function test_the_roster_shows_the_facts_and_each_confirmed_person_in_each_state_by_name(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $this->scriptRoster($this->tonight(), [
            self::registrant('zed', 'Zed Waiting', ['waiverCurrent' => false, 'guestCount' => 2]),
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'hasPhoto' => true]),
            self::registrant('bob', 'Bob Absent', ['noShowMeetingIds' => [$meeting]]),
            self::registrant('cat', 'Cat Completed', ['attendance' => 'attended', 'completedAt' => A::MOMENT]),
            self::registrant('held', 'Held Unpaid', ['state' => 'awaitingPayment']),
            self::registrant('gone', 'Gone Person', ['state' => 'canceled']),
        ], [
            self::checkIn('amy', 'Amy Arrived', $meeting, ['late' => true]),
            self::checkIn('cat', 'Cat Completed', $meeting),
        ]);

        $page = $this->get('/portal/teaching/'.A::id(self::CLASS_WORD));

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder(['Woodshop basics', 'When', $this->now->format('D j F'), '6:00 pm to 8:00 pm', 'Where', 'Area one', 'Registered', '8', 'Checked in', '5']);
        $page->assertSeeTextInOrder(['Amy Arrived', 'Checked in 11:02 AM', 'Bob Absent', 'No-show', 'Cat Completed', 'Checked in 11:02 AM', 'Completed', 'Zed Waiting', '2 guests', 'Waiver not signed', 'Not checked in']);
        $page->assertDontSeeText('Held Unpaid')->assertDontSeeText('Gone Person');
        $page->assertSee('src="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/registrations/'.A::id('amy').'/photo"', false);
        $page->assertSee('<button type="submit" class="btn btn-outline-secondary w-100 mh-roster__toggle active" aria-pressed="true">', false);
        $this->assertSame($meeting, $this->api->callsTo('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns')[0]['query']['meetingId']);
    }

    public function test_each_mark_calls_its_one_operation_and_comes_back_to_the_roster_at_the_meeting(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $registrant = self::registrant('amy', 'Amy Arrived');
        $checkIn = self::checkIn('amy', 'Amy Arrived', $meeting);
        $marks = [
            ['POST', self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('a', 32)], 'POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns', 201, $checkIn, ['meetingId' => $meeting, 'eventRegistrationId' => A::id('amy')]],
            ['PATCH', self::person('amy').'/checkIns/'.A::id('amyC'), ['late' => '1'], 'PATCH', '/api/v1/eventCheckIns/'.A::id('amyC'), 200, $checkIn, ['late' => true]],
            ['PATCH', self::person('amy').'/checkIns/'.A::id('amyC'), ['leftEarly' => '0'], 'PATCH', '/api/v1/eventCheckIns/'.A::id('amyC'), 200, $checkIn, ['leftEarly' => false]],
            ['DELETE', self::person('amy').'/checkIns/'.A::id('amyC'), [], 'DELETE', '/api/v1/eventCheckIns/'.A::id('amyC'), 204, null, null],
            ['PUT', self::person('amy').'/noShow', [], 'PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/noShows/'.$meeting, 200, $registrant, null],
            ['DELETE', self::person('amy').'/noShow', [], 'DELETE', '/api/v1/eventRegistrations/'.A::id('amy').'/noShows/'.$meeting, 200, $registrant, null],
            ['PUT', self::person('amy').'/completion', [], 'PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/completion', 200, $registrant, []],
            ['DELETE', self::person('amy').'/completion', [], 'DELETE', '/api/v1/eventRegistrations/'.A::id('amy').'/completion', 200, $registrant, null],
        ];
        foreach ($marks as [$method, $address, $input, $apiMethod, $apiPath, $status, $answer, $body]) {
            $this->api->answer($apiMethod, $apiPath, $status, $answer);

            $this->from(self::card())->call($method, $address, $input)->assertRedirect(self::card());

            $calls = $this->api->callsTo($apiMethod, $apiPath);
            $this->assertSame($body, $calls[count($calls) - 1]['body'], $method.' '.$address);
        }
        $this->assertSame(str_repeat('a', 32), $this->api->callsTo('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns')[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_class_granting_two_certifications_asks_which_were_earned_sends_the_ones_ticked_and_names_them_after(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $granted = [['id' => A::id('router'), 'name' => 'Router table'], ['id' => A::id('saw'), 'name' => 'Table saw']];
        $event = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), 1, true, ['grantedCertifications' => $granted]);
        $amy = self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']);
        $cat = self::registrant('cat', 'Cat Completed', ['attendance' => 'attended', 'completedAt' => A::MOMENT, 'earnedCertifications' => [$granted[1]]]);
        $this->scriptRoster($event, [$amy, $cat], [self::checkIn('amy', 'Amy Arrived', $meeting), self::checkIn('cat', 'Cat Completed', $meeting)]);

        $roster = $this->get(self::card())->assertOk();

        $roster->assertSee('<a class="btn btn-outline-primary w-100" href="'.self::person('amy').'/completion" data-mh-modal>Mark completed', false);
        $roster->assertDontSee('<form method="post" action="'.self::person('amy').'/completion"', false);
        $roster->assertSeeTextInOrder(['Cat Completed', 'Completed', 'Table saw', 'Undo']);

        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD), 200, $event);
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/registrations', 200, A::list([$amy, $cat]));
        $form = $this->get(self::person('amy').'/completion')->assertOk();

        $form->assertSee('data-mh-modal-body', false)->assertSeeTextInOrder(['Mark completed', 'Amy Arrived', 'Router table', 'Table saw', 'Cancel', 'Mark completed']);
        $form->assertSee('action="'.self::person('amy').'/completion"', false)->assertSee('<input type="hidden" name="_method" value="PUT">', false);
        $this->assertSame(2, substr_count((string) $form->getContent(), 'type="checkbox" name="certificationIds[]"'));
        $this->assertSame(2, substr_count((string) $form->getContent(), ' checked>'));

        $this->api->answer('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/completion', 200, $amy);
        $this->from(self::person('amy').'/completion')->put(self::person('amy').'/completion', ['certificationIds' => ['', A::id('saw')]])->assertRedirect(self::card());

        $this->assertSame(['certificationIds' => [A::id('saw')]], $this->api->callsTo('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/completion')[0]['body']);
    }

    public function test_a_class_granting_one_certification_keeps_the_rows_own_mark_completed(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $granted = [['id' => A::id('router'), 'name' => 'Router table']];
        $event = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), 1, true, ['grantedCertifications' => $granted]);
        $this->scriptRoster($event, [
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']),
            self::registrant('cat', 'Cat Completed', ['attendance' => 'attended', 'completedAt' => A::MOMENT, 'earnedCertifications' => $granted]),
        ], [self::checkIn('amy', 'Amy Arrived', $meeting), self::checkIn('cat', 'Cat Completed', $meeting)]);

        $roster = $this->get(self::card())->assertOk();

        $roster->assertSee('<form method="post" action="'.self::person('amy').'/completion"', false);
        $roster->assertDontSee('href="'.self::person('amy').'/completion"', false);
        $roster->assertDontSee('data-testid="rosterRowEarned"', false);
    }

    public function test_a_person_who_arrived_and_waits_on_the_waiver_is_shown_so_with_undo_for_the_check_in(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $this->scriptRoster($this->tonight(), [self::registrant('zed', 'Zed Waiting', ['waiverCurrent' => false])], [
            self::checkIn('zed', 'Zed Waiting', $meeting, ['checkedInAt' => null, 'waiverCurrent' => false]),
        ]);

        $page = $this->get(self::card())->assertOk();

        $page->assertSeeTextInOrder(['Zed Waiting', 'Waiver not signed', 'Arrived, waiver not signed', 'Undo', 'Mark completed']);
        $page->assertSee('action="'.self::person('zed').'/checkIns/'.A::id('zedC').'"', false);
        $page->assertDontSeeText('Not checked in')->assertDontSee('data-testid="rosterRowToggles"', false);
    }

    public function test_a_class_of_several_meetings_chooses_todays_and_offers_each_by_date(): void
    {
        $this->signInTeaching();
        $event = self::taught(self::CLASS_WORD, 'Woodshop series', $this->now->modify('-7 days')->setTime(18, 0), 3);
        $this->scriptRoster($event, [self::registrant('amy', 'Amy Arrived')]);

        $page = $this->get('/portal/teaching/'.A::id(self::CLASS_WORD))->assertOk();

        $page->assertSeeTextInOrder([$this->now->modify('-7 days')->format('D j M'), $this->now->format('D j M'), $this->now->modify('+7 days')->format('D j M')]);
        $this->assertMatchesRegularExpression('#href="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id(self::CLASS_WORD.'m1').'"\s+aria-current="true"#', (string) $page->getContent(), 'Today\'s meeting is the one chosen.');
        $this->assertSame(A::id(self::CLASS_WORD.'m1'), $this->api->callsTo('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns')[0]['query']['meetingId']);

        $this->get('/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id(self::CLASS_WORD.'m2'))->assertOk()
            ->assertSee('action="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id(self::CLASS_WORD.'m2').'/registrations/'.A::id('amy').'/checkIn"', false);
        $this->assertSame(A::id(self::CLASS_WORD.'m2'), $this->api->callsTo('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns')[1]['query']['meetingId']);
        $this->get('/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id('noSuchMeeting'))->assertNotFound();
    }

    public function test_a_refused_mark_is_shown_at_the_top_in_the_servers_words_with_the_roster_as_it_stands(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived')]);
        $this->api->answer('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/completion', 409, A::refusal('attendanceSubmitted', 'This class\'s attendance is already submitted.'));

        $this->from(self::card())->put(self::person('amy').'/completion')->assertRedirect(self::card());

        $this->get(self::card())->assertOk()->assertSee('data-testid="markRefused"', false)
            ->assertSeeTextInOrder(['This class\'s attendance is already submitted.', 'Amy Arrived', 'Not checked in']);
    }

    public function test_submit_attendance_counts_what_it_submits_and_goes_to_the_list_which_says_so(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $this->scriptRoster($this->tonight(), [
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'completedAt' => A::MOMENT]),
            self::registrant('bob', 'Bob Arrived', ['attendance' => 'attended']),
            self::registrant('cat', 'Cat Absent'),
        ], [self::checkIn('amy', 'Amy Arrived', $meeting), self::checkIn('bob', 'Bob Arrived', $meeting)]);

        $this->get(self::card())->assertOk()
            ->assertSeeTextInOrder(['Submit attendance', 'Submit attendance?', '2 checked in, 1 completed, 1 did not come.'])
            ->assertSee('action="'.self::card().'/attendanceSubmission"', false);

        $this->api->answer('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/attendanceSubmission', 200, $this->tonight());
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->post(self::card().'/attendanceSubmission', ['idempotencyKey' => str_repeat('b', 32)])->assertRedirect('http://localhost/portal/teaching');

        $this->assertSame(str_repeat('b', 32), $this->api->callsTo('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/attendanceSubmission')[0]['headers']['Idempotency-Key'] ?? null);
        $this->get('/portal/teaching')->assertOk()->assertSee('data-testid="done"', false)->assertSeeText('Attendance submitted');
        $this->get('/portal/teaching')->assertOk()->assertDontSeeText('Attendance submitted');
    }

    public function test_a_roster_refused_for_the_second_factor_leads_to_giving_it_again(): void
    {
        $this->signInTeaching(true, false);
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD), 200, self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), 1, false));
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/registrations', 403, A::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, ['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);

        $page = $this->get('/portal/teaching/'.A::id(self::CLASS_WORD))->assertOk();

        $page->assertSee('data-testid="rosterRefused"', false)->assertSeeText('Give your second factor again.')
            ->assertSee('data-testid="confirmDialog"', false)->assertSee('href="#confirmDialog"', false);
        $page->assertDontSee('data-testid="submitAttendance"', false);
    }

    public function test_a_mark_refused_for_the_second_factor_goes_back_to_the_roster_with_the_dialog(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $this->api->answer('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/noShows/'.$meeting, 403, A::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, ['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);

        $this->from(self::card())->put(self::person('amy').'/noShow')->assertRedirect(self::card());

        $this->assertIsArray(session(Reauthentications::DIALOG_KEY), 'The roster draws the dialog.');
    }

    public function test_the_photo_is_passed_on_from_the_server_and_kept_nowhere(): void
    {
        $this->signInTeaching();
        $this->api->answerFile('GET', '/api/v1/eventRegistrations/'.A::id('amy').'/photo', 'sample photo bytes', 'image/png', 'photo.png');

        $photo = $this->get('/portal/teaching/'.A::id(self::CLASS_WORD).'/registrations/'.A::id('amy').'/photo');

        $photo->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('sample photo bytes', $photo->getContent());
    }

    public function test_the_home_shows_the_class_taught_today_with_its_counts_and_the_way_to_its_roster(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([
            self::taught('nextWeek', 'Laser cutting', $this->now->modify('+6 days')->setTime(18, 0)),
            $this->tonight(),
        ]));

        $page = $this->get('/portal')->assertOk();

        $page->assertSee('data-testid="teachingCard"', false)
            ->assertSeeTextInOrder(['Teaching', 'Woodshop basics', $this->now->format('D j F').', 6:00 pm · Area one', '8 registered, 5 checked in', 'Open the roster'])
            ->assertSee('href="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'" data-testid="teachingOpen"', false);
        $taught = [];
        foreach ($this->api->callsTo('GET', '/api/v1/events') as $call) {
            if (isset($call['query']['instructorId'])) {
                $taught[] = $call['query'];
            }
        }
        $this->assertCount(1, $taught, 'The card costs the home one call.');
        $this->assertSame('true', $taught[0]['coming'] ?? null);
    }

    public function test_the_home_of_a_person_who_does_not_teach_asks_nothing_for_the_card(): void
    {
        $this->signInTeaching(false);

        $this->get('/portal')->assertOk()->assertDontSee('data-testid="teachingCard"', false);

        $this->assertSame([], array_filter($this->api->callsTo('GET', '/api/v1/events'), static fn (array $call): bool => isset($call['query']['instructorId'])));
    }

    public function test_my_registrations_says_checked_in_completed_and_no_show_where_the_registration_answers_them(): void
    {
        $this->signInTeaching(false);
        $registration = static fn (string $word, string $title, array $fields): array => [
            'id' => A::id($word), 'eventId' => A::id($word.'Event'), 'eventTitle' => $title, 'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => C::money(2000), 'invoiceId' => null, 'withoutCharge' => false, 'reason' => null, 'createdAt' => A::MOMENT,
            'confirmedAt' => null, 'canceledAt' => null, 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'mayCancelUntil' => null, 'guestCount' => 0, 'restsOn' => [], 'heldUp' => [], 'passIssuedAt' => null,
            'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, ...$fields,
        ];
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([
            $registration('came', 'A class attended', ['checkedInAt' => $this->now->setTime(18, 2)->format(C::MOMENT), 'attendance' => 'attended', 'completedAt' => A::MOMENT]),
            $registration('missed', 'A class missed', ['attendance' => 'noShow']),
        ]));

        $this->get('/portal/registrations')->assertOk()
            ->assertSeeTextInOrder(['A class attended', 'Registered', 'Checked in 6:02 PM', 'Completed', 'A class missed', 'Registered', 'No-show']);
    }
}
