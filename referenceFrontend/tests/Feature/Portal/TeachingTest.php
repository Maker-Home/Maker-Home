<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\Admin\Reauthentications;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * Teaching on the member's side (docs/design.md POR-12, EVT-9, EVT-10, EVT-11), with the client faked:
 * the menu's entry for everyone signed in, and on the offline page; the list of classes, today's first, and
 * with none; a class's roster with its facts and each state of a row; each mark's call and where it comes
 * back to; the choice of meeting; a refusal shown; Submit attendance and where it goes; the lead to the
 * second factor; the photo's address; the card on the home; and the three words of My registrations.
 * Then the ID check step and the guests: each state of the row, the counts with the guests apart, Check ID
 * and Photo with their calls in order and their refusals, the photo kept nowhere, and the guest buttons.
 */
final class TeachingTest extends PortalTestCase
{
    /** The class most tests open. */
    private const string CLASS_WORD = 'woodClass';

    /** A picture's bytes: the eight bytes that begin every PNG, and a little more. */
    private const string PICTURE = "\x89PNG\r\n\x1a\nsampleOrientationBytes";

    /** Now, for every test: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/walkInCodes', 200, A::list([]));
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

    public function test_the_menu_offers_teaching_to_a_person_who_teaches_nothing_and_the_offline_page_draws_it(): void
    {
        $this->signInTeaching(false);

        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/portal/teaching"\s*><span class="nav-link-title">Teaching</span></a>#', self::barOf($this->get('/portal')));
        $this->get('/portal/offline')->assertSee('<span class="nav-link disabled" aria-disabled="true"><span class="nav-link-title">Teaching</span></span>', false);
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

    public function test_with_no_class_and_no_practice_class_the_list_says_so(): void
    {
        $this->signInTeaching(false);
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
        // The class's one meeting, this evening, has started, so its attendance can be submitted now.
        $this->travelTo($this->now->setTime(18, 30));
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
            'confirmedAt' => null, 'canceledAt' => null, 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'mayCancelUntil' => null, 'guestCount' => 0, 'restsOn' => [], 'heldUp' => [], 'noShow' => null, 'passIssuedAt' => null,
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

    /**
     * The class most tests open, with an ID check step and guests: 8 registered bringing 4 guests, and 5
     * checked in bringing 2.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function tonightWithGuests(array $fields = []): array
    {
        $event = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), 1, true, ['asksIdentityCheck' => true, 'registeredGuestCount' => 4, ...$fields]);
        $event['meetings'][0]['guestsCheckedInCount'] = 2;

        return $event;
    }

    /**
     * The roster with Amy checked in, her ID still to check and two of her three guests here, and Bob not
     * checked in, his ID checked and one guest.
     *
     * @param  array<string, mixed>  $event  The class.
     */
    private function scriptGuestsAndChecks(array $event): void
    {
        $meeting = A::id(self::CLASS_WORD.'m0');
        $this->scriptRoster($event, [
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'guestCount' => 3, 'identityCheck' => ['needed' => true, 'checkedAt' => null, 'hasOrientationPhoto' => false]]),
            self::registrant('bob', 'Bob Waiting', ['guestCount' => 1, 'hasPhoto' => true, 'identityCheck' => ['needed' => false, 'checkedAt' => A::MOMENT, 'hasOrientationPhoto' => false]]),
        ], [self::checkIn('amy', 'Amy Arrived', $meeting, ['guestCount' => 3, 'guestsPresent' => 2])]);
    }

    /**
     * Script what the ID check's form reads: the class and its roster.
     *
     * @param  array<string, mixed>  $registrant  Amy's registration.
     */
    private function scriptCheckForm(array $registrant): void
    {
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD), 200, $this->tonightWithGuests());
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/registrations', 200, A::list([$registrant]));
    }

    /**
     * Amy, whose ID is still to check.
     *
     * @return array<string, mixed>
     */
    private static function amyToCheck(): array
    {
        return self::registrant('amy', 'Amy Arrived', ['identityCheck' => ['needed' => true, 'checkedAt' => null, 'hasOrientationPhoto' => false]]);
    }

    /**
     * Assert that nothing the session holds carries the picture's bytes.
     */
    private function assertPictureKeptNowhere(): void
    {
        $this->assertStringNotContainsString('sampleOrientationBytes', serialize($this->app->make('session.store')->all()), 'The photo is kept nowhere by the frontend.');
    }

    public function test_a_class_with_an_id_check_step_and_guests_draws_each_state_and_counts_the_guests_apart(): void
    {
        $this->signInTeaching();
        $this->scriptGuestsAndChecks($this->tonightWithGuests());

        $page = $this->get(self::card())->assertOk();

        $page->assertSeeTextInOrder(['Registered', '8, and 4 guests', 'Checked in', '5, and 2 guests']);
        $page->assertSeeTextInOrder(['Amy Arrived', 'Guests here: 2 of 3', 'ID not checked', 'Check ID', 'Checked in 11:02 AM', 'Bob Waiting', '1 guest', 'ID checked', 'Photo', 'Not checked in']);
        $page->assertSee('href="'.self::person('amy').'/identityCheck" data-mh-modal data-testid="rosterRowCheckId"', false);
        $page->assertSee('href="'.self::person('bob').'/orientationPhoto" data-mh-modal data-testid="rosterRowOrientationPhoto"', false);
        $html = (string) $page->getContent();
        $this->assertSame(2, substr_count($html, '<form method="post" action="'.self::person('amy').'/checkIns/'.A::id('amyC').'" class="mh-roster__form" data-testid="rosterRowGuests'));
        $page->assertSee('name="guestsPresent" value="1"', false)->assertSee('name="guestsPresent" value="3"', false);
        $this->assertMatchesRegularExpression('#<script src="/assets/camera\.js\?v=\d+" defer></script>#', $html, 'The page loads the camera for the photo form in its modal.');
    }

    public function test_a_class_without_guests_or_an_id_check_says_neither(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived')]);

        $page = $this->get(self::card())->assertOk();

        $page->assertSeeTextInOrder(['Registered', '8', 'Checked in', '5']);
        $page->assertDontSeeText('guests')->assertDontSeeText('ID not checked')->assertDontSee('camera.js', false);
    }

    public function test_the_list_and_the_home_say_the_guests_apart_for_a_class_that_brings_any(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([$this->tonightWithGuests()]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([$this->tonightWithGuests()]));

        $this->get('/portal/teaching')->assertOk()->assertSeeText('8 registered and 4 guests, 5 checked in and 2 guests');
        $this->get('/portal')->assertOk()->assertSeeText('8 registered and 4 guests, 5 checked in and 2 guests');
    }

    public function test_check_id_records_the_check_then_the_photo_in_that_order_and_comes_back_to_the_roster(): void
    {
        $this->signInTeaching();
        $this->scriptCheckForm(self::amyToCheck());

        $form = $this->get(self::person('amy').'/identityCheck')->assertOk();

        $form->assertSee('data-mh-modal-body', false)->assertSee('enctype="multipart/form-data"', false)
            ->assertSeeTextInOrder(['Check ID', 'Amy Arrived', 'Document type', 'Driving license', 'ID card', 'Passport', 'Orientation photo', 'A PNG, JPEG, GIF or WebP picture.', 'Take a picture', 'Save']);
        $form->assertDontSeeText('Proof of address');
        $form->assertSee('action="'.self::person('amy').'/identityCheck"', false)->assertSee('name="idempotencyKey"', false)->assertDontSee('name="_method"', false);
        $form->assertSee('data-mh-camera="identityCheck-photo"', false)->assertSee('id="identityCheck-photo" name="photo"', false);
        $this->assertDoesNotMatchRegularExpression('#name="photo"[^>]*required#', (string) $form->getContent(), 'The photo is not required.');

        $record = '/api/v1/eventRegistrations/'.A::id('amy').'/identityCheck';
        $photo = '/api/v1/eventRegistrations/'.A::id('amy').'/orientationPhoto';
        $this->api->answer('POST', $record, 201, ['needed' => false, 'checkedAt' => A::MOMENT, 'hasOrientationPhoto' => false]);
        $this->post(self::person('amy').'/identityCheck', ['documentType' => 'passport', 'idempotencyKey' => str_repeat('c', 32)])->assertRedirect(self::card());
        $this->assertSame(['documentType' => 'passport'], $this->api->callsTo('POST', $record)[0]['body']);
        $this->assertSame(str_repeat('c', 32), $this->api->callsTo('POST', $record)[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertSame([], $this->api->callsTo('PUT', $photo), 'With no photo, the check alone is sent.');

        $this->api->answer('POST', $record, 201, ['needed' => false, 'checkedAt' => A::MOMENT, 'hasOrientationPhoto' => false]);
        $this->api->answer('PUT', $photo, 204);
        $this->post(self::person('amy').'/identityCheck', ['documentType' => 'idCard', 'idempotencyKey' => str_repeat('d', 32), 'photo' => UploadedFile::fake()->createWithContent('id.png', self::PICTURE)])
            ->assertRedirect(self::card())->assertSessionMissing('errors');
        $sent = array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => in_array($call['path'], [$record, $photo], true)));
        $this->assertSame(['POST '.$record, 'POST '.$record, 'PUT '.$photo], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $sent), 'The check, then the photo.');
        $this->assertSame(self::PICTURE, $sent[2]['body']);
        $this->assertPictureKeptNowhere();
    }

    public function test_a_photo_refused_once_the_check_is_recorded_goes_back_to_the_photo_form_in_the_servers_words_and_is_kept_nowhere(): void
    {
        $this->signInTeaching();
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.A::id('amy').'/identityCheck', 201, ['needed' => false, 'checkedAt' => A::MOMENT, 'hasOrientationPhoto' => false]);
        $this->api->answer('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/orientationPhoto', 422, A::refusal('fileRefused', 'That file is not a picture we can use.'));

        $this->post(self::person('amy').'/identityCheck', ['documentType' => 'drivingLicense', 'idempotencyKey' => str_repeat('e', 32), 'photo' => UploadedFile::fake()->createWithContent('id.png', self::PICTURE)])
            ->assertRedirect(self::person('amy').'/orientationPhoto');

        $this->assertPictureKeptNowhere();
        $this->scriptCheckForm(self::registrant('amy', 'Amy Arrived', ['identityCheck' => ['needed' => false, 'checkedAt' => A::MOMENT, 'hasOrientationPhoto' => false]]));
        $form = $this->get(self::person('amy').'/orientationPhoto')->assertOk();
        $form->assertSeeTextInOrder(['Orientation photo', 'Amy Arrived', 'That file is not a picture we can use.', 'Orientation photo', 'Save'])->assertDontSeeText('Document type');
    }

    public function test_photo_alone_sends_the_picture_as_a_put_and_comes_back_to_the_roster(): void
    {
        $this->signInTeaching();
        $this->scriptCheckForm(self::registrant('amy', 'Amy Arrived', ['identityCheck' => ['needed' => false, 'checkedAt' => A::MOMENT, 'hasOrientationPhoto' => false]]));

        $form = $this->get(self::person('amy').'/orientationPhoto')->assertOk();

        $form->assertSeeTextInOrder(['Orientation photo', 'Amy Arrived', 'Orientation photo', 'Take a picture', 'Save'])->assertDontSeeText('Document type');
        $form->assertSee('<input type="hidden" name="_method" value="PUT">', false)->assertDontSee('name="idempotencyKey"', false);
        $this->api->answer('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/orientationPhoto', 204);
        $this->put(self::person('amy').'/orientationPhoto', ['photo' => UploadedFile::fake()->createWithContent('id.png', self::PICTURE)])->assertRedirect(self::card());
        $this->assertSame(self::PICTURE, $this->api->callsTo('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/orientationPhoto')[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.A::id('amy').'/identityCheck'));
    }

    public function test_a_check_refused_is_shown_on_its_form_and_sends_no_photo(): void
    {
        $this->signInTeaching();
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.A::id('amy').'/identityCheck', 422, A::refusal('ownRecord', 'You cannot check your own ID.'));

        $this->post(self::person('amy').'/identityCheck', ['documentType' => 'passport', 'idempotencyKey' => str_repeat('f', 32), 'photo' => UploadedFile::fake()->createWithContent('id.png', self::PICTURE)])
            ->assertRedirect(self::person('amy').'/identityCheck');

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/orientationPhoto'));
        $this->assertPictureKeptNowhere();
        $this->scriptCheckForm(self::amyToCheck());
        $this->get(self::person('amy').'/identityCheck')->assertOk()->assertSeeTextInOrder(['Check ID', 'You cannot check your own ID.', 'Document type'])
            ->assertSee('<option value="passport" selected>', false);
    }

    public function test_mark_completed_refused_for_the_id_check_is_shown_at_the_top_in_the_servers_words(): void
    {
        $this->signInTeaching();
        $refusal = A::refusal('identityCheckNeeded', 'Check this person\'s ID before marking them completed: Orientation requires it.');
        $refusal['error']['certifications'] = [['id' => A::id('orient'), 'name' => 'Orientation']];
        $this->api->answer('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/completion', 422, $refusal);

        $this->from(self::card())->put(self::person('amy').'/completion')->assertRedirect(self::card());

        $this->scriptGuestsAndChecks($this->tonightWithGuests());
        $this->get(self::card())->assertOk()->assertSee('data-testid="markRefused"', false)
            ->assertSeeTextInOrder(['Check this person\'s ID before marking them completed: Orientation requires it.', 'Amy Arrived', 'ID not checked', 'Mark completed']);
    }

    public function test_a_guest_button_sends_how_many_came_and_comes_back_to_the_roster(): void
    {
        $this->signInTeaching();
        $checkIn = self::checkIn('amy', 'Amy Arrived', A::id(self::CLASS_WORD.'m0'), ['guestCount' => 3, 'guestsPresent' => 1]);
        $this->api->answer('PATCH', '/api/v1/eventCheckIns/'.A::id('amyC'), 200, $checkIn);

        $this->from(self::card())->patch(self::person('amy').'/checkIns/'.A::id('amyC'), ['guestsPresent' => '1'])->assertRedirect(self::card());

        $this->assertSame(['guestsPresent' => 1], $this->api->callsTo('PATCH', '/api/v1/eventCheckIns/'.A::id('amyC'))[0]['body']);
    }

    public function test_no_guest_button_once_attendance_is_submitted_and_no_control_where_the_person_may_not_take_it(): void
    {
        $this->signInTeaching();
        $locked = $this->tonightWithGuests();
        $locked['yours']['mayTakeAttendance'] = false;
        $this->scriptGuestsAndChecks($this->tonightWithGuests(['attendanceSubmittedAt' => A::MOMENT]));
        $this->scriptGuestsAndChecks($locked);

        $submitted = $this->get(self::card())->assertOk();

        $submitted->assertSeeText('Guests here: 2 of 3')->assertDontSee('name="guestsPresent"', false);
        $page = $this->get(self::card())->assertOk();
        $page->assertSeeTextInOrder(['Guests here: 2 of 3', 'ID not checked', 'ID checked'])->assertDontSee('name="guestsPresent"', false)
            ->assertDontSee('/identityCheck"', false)->assertDontSee('/orientationPhoto"', false)->assertDontSee('camera.js', false);
    }

    public function test_a_person_with_an_orientation_photo_is_offered_no_photo_by_an_instructor_neither_on_the_row_nor_in_check_id(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonightWithGuests(), [
            self::registrant('amy', 'Amy Arrived', ['identityCheck' => ['needed' => true, 'checkedAt' => null, 'hasOrientationPhoto' => true]]),
            self::registrant('bob', 'Bob Waiting', ['identityCheck' => ['needed' => false, 'checkedAt' => A::MOMENT, 'hasOrientationPhoto' => true]]),
        ]);

        $this->get(self::card())->assertOk()->assertSeeText('ID checked')->assertDontSee('data-testid="rosterRowOrientationPhoto"', false);

        $this->get(self::person('amy').'/identityCheck')->assertOk()->assertSeeText('Document type')
            ->assertDontSee('name="photo"', false)->assertDontSeeText('Orientation photo');
    }

    public function test_submit_attendance_refused_for_an_id_check_stays_on_the_roster_with_the_servers_words_at_the_top(): void
    {
        // The class's one meeting, this evening, has started, so its attendance can be submitted now.
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $this->api->answer('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/attendanceSubmission', 422, A::refusal('identityCheckNeeded', 'Amy Arrived is marked completed and has no ID check on record.'));

        $this->from(self::card())->post(self::card().'/attendanceSubmission', ['idempotencyKey' => str_repeat('h', 32)])->assertRedirect(self::card());

        $this->scriptGuestsAndChecks($this->tonightWithGuests());
        $this->get(self::card())->assertOk()->assertSee('data-testid="markRefused"', false)
            ->assertSeeTextInOrder(['Amy Arrived is marked completed and has no ID check on record.', 'Amy Arrived', 'Submit attendance']);
    }

    public function test_a_photo_refused_because_one_exists_is_shown_on_its_form_in_the_servers_words(): void
    {
        $this->signInTeaching();
        $this->api->answer('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/orientationPhoto', 409, A::refusal('orientationPhotoExists', 'This person has an orientation photo already. An admin can replace it.'));

        $this->put(self::person('amy').'/orientationPhoto', ['photo' => UploadedFile::fake()->createWithContent('id.png', self::PICTURE)])->assertRedirect(self::person('amy').'/orientationPhoto');

        $this->assertPictureKeptNowhere();
        $this->scriptCheckForm(self::registrant('amy', 'Amy Arrived', ['identityCheck' => ['needed' => false, 'checkedAt' => A::MOMENT, 'hasOrientationPhoto' => false]]));
        $this->get(self::person('amy').'/orientationPhoto')->assertOk()->assertSeeTextInOrder(['Orientation photo', 'This person has an orientation photo already. An admin can replace it.', 'Save']);
    }
}
