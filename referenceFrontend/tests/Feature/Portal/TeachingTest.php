<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\ShowCourseText;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Services\Portal\PracticeClass;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CourseAnswers;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * Teaching on the member's side (docs/design.md POR-12, EVT-9, EVT-10, EVT-11, AGR-6), with the client
 * faked: the menu's entry for everyone signed in, and on the offline page; the list of classes, today's
 * first, and with none; the card in the order an instructor works: its top, its groups and each row's one
 * button, the person's sheet that More opens, the waiting row, Mark completed once the last meeting has
 * started, and the card once submitted; each mark's call and where it comes back to; the choice of
 * meeting; a refusal shown; the lead to the second factor; the photo's address; the card on the home;
 * Roster in the home's Utilities card (POR-22), with the classes it asks among; the three words of My registrations; and that the card shows nothing of an ID check.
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
        $this->giveClassesReads();
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/courses/'.A::id('course'), 404, A::refusal('notFound', 'This was not found.'));
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/eventWaitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/signatureRequests', 200, A::list([]));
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
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => $mayTake, 'maySubmitAttendance' => $mayTake],
            'instructors' => [['id' => A::id('signedIn'), 'etag' => '"r0ad600f284e24ff14fdd05e69b2a7859"', 'name' => 'Sample Member', 'hasPhoto' => false]],
        ], $meetings);
        if ($mayTake) {
            $event['registeredCount'] = 8;
            foreach ($event['meetings'] as $at => $meeting) {
                $event['meetings'][$at] = [...$meeting, 'checkedInCount' => 5, 'noShowCount' => 1];
            }
        }

        return ['etag' => '"r2ae9fdeec76eaae25a88f428cc7e582b"', ...$event, ...$fields];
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
            'id' => A::id($word),
            'etag' => '"rdc1f32cd6d1472a07098cdf4418e810c"', 'person' => ['id' => A::id($word.'P'), 'etag' => '"r9e5ea0774cafba493242eb7c0b664d97"', 'name' => $name], 'state' => 'confirmed', 'toSign' => [], 'guestCount' => 0,
            'passIssuedAt' => null, 'hasPhoto' => false, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShowMeetingIds' => [], ...$fields,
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
            'id' => A::id($registrationWord.'C'),
            'etag' => '"r733e82b222b85742d03e1ca3e5a16f23"', 'meetingId' => $meetingId, 'eventRegistrationId' => A::id($registrationWord), 'person' => ['id' => A::id($registrationWord.'P'), 'etag' => '"r88eeeb9d1ea60f7469142ec66ecaa4b3"', 'name' => $name],
            'guestCount' => 0, 'guestsPresent' => 0, 'arrivedAt' => $at, 'checkedInAt' => $at, 'toSign' => [], 'late' => false, 'leftEarly' => false, 'credentialType' => null, ...$fields,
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

    public function test_the_menu_has_no_teaching_entry_and_the_old_address_answers_301_to_classes(): void
    {
        $this->signInTeaching(false);

        $bar = self::barOf($this->get('/portal'));
        $this->assertStringNotContainsString('<span class="nav-link-title">Teaching</span>', $bar);
        $this->assertStringContainsString('<span class="nav-link-title">Classes</span>', $bar);
        $this->get('/portal/offline')->assertDontSee('<span class="nav-link-title">Teaching</span>', false);
        $this->get('/portal/teaching')->assertStatus(301)->assertRedirect('http://localhost/portal/classes');
    }

    public function test_classes_is_marked_in_the_menu_on_its_own_page(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $page = $this->get('/portal/classes');

        self::assertPortalPage($page);
        $this->assertMatchesRegularExpression('#href="http://localhost/portal/classes"\s+aria-current="page"\s*><span class="nav-link-title">Classes</span>#', self::barOf($page));
    }

    public function test_a_classs_roster_marks_classes_in_the_menu_and_its_back_link_names_classes(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived')]);
        $card = $this->get(self::card())->assertOk();
        $this->assertMatchesRegularExpression('#href="http://localhost/portal/classes"\s+aria-current="page"\s*><span class="nav-link-title">Classes</span>#', self::barOf($card));
        $this->assertMatchesRegularExpression('#<a class="mh-page-header__back" href="http://localhost/portal/classes">.*?</svg>\s*Classes</a>#s', (string) $card->getContent());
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
            self::taught('elsewhere', 'Taught elsewhere', $this->now->modify('+2 days'), 1, false, ['registration' => 'none']),
        ]));

        $page = $this->get('/portal/classes');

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

    public function test_an_instructor_whose_role_reads_every_event_has_the_list_read_in_one_span_back_and_ahead(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->answer('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->sessionId, ['events.event.view'], 'Sample Member', 'member@example.org'));
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([self::taught('nextWeek', 'Laser cutting', $this->now->modify('+6 days')->setTime(18, 0))]));
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));

        $this->get('/portal/classes')->assertOk()->assertSeeText('Laser cutting');

        $spans = [];
        foreach ($this->api->callsTo('GET', '/api/v1/events') as $call) {
            if (isset($call['query']['instructorId'], $call['query']['from'])) {
                $spans[] = [$call['query']['from'], $call['query']['until'] ?? null];
            }
        }
        $this->assertSame([[$this->now->modify('-92 days')->format('Y-m-d'), $this->now->modify('+92 days')->format('Y-m-d')]], $spans, 'The server holds such a caller to no most days, so one call reads both spans.');
    }

    public function test_with_no_class_and_no_practice_class_the_list_says_so(): void
    {
        $this->signInTeaching(false);
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/courses', 200, A::list([[
            'id' => A::id('wood'),
            'etag' => '"r8240fc8ef7454fab03d501c4b47eea88"', 'name' => 'Woodshop basics', 'description' => "A sample course.\n", 'pricingLevels' => PricingLevelAnswers::one(null, null, null),
            'lengthSeconds' => 7200, 'seats' => 6, 'categories' => [],
            'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'agreementsAsked' => false, 'grantedCertifications' => [], 'refreshedCertifications' => [], 'requiredCertifications' => [],
            'rosterType' => 'standard', 'rosterTypeDeclared' => true, 'pricingLevelChangeHoursBefore' => null, 'itemIds' => [], 'keepsMaterialsFee' => false, 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [], 'needsMoreInstructors' => false, 'lastClass' => null, 'nextClass' => null,
            'yours' => ['classRequest' => null, 'mayRequest' => false, 'missing' => null, 'instructor' => ['active' => true], 'instructorApplication' => null, 'mayApply' => false],
            'retiredAt' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ]]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/teachingOffers', 200, A::list([]));

        $this->get('/portal/classes')->assertOk()->assertSee('data-testid="nothingToTeach"', false)->assertSeeText('No classes to teach');
    }

    public function test_each_mark_calls_its_one_operation_and_comes_back_to_the_roster_at_the_meeting(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $registrant = self::registrant('amy', 'Amy Arrived');
        $checkIn = self::checkIn('amy', 'Amy Arrived', $meeting);
        $marks = [
            ['POST', self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('a', 32)], 'POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns', 201, $checkIn, ['meetingId' => $meeting, 'eventRegistrationId' => A::id('amy')]],
            ['PATCH', self::person('amy').'/checkIns/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'late' => '1'], 'PATCH', '/api/v1/eventCheckIns/'.A::id('amyC'), 200, $checkIn, ['late' => true]],
            ['PATCH', self::person('amy').'/checkIns/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'leftEarly' => '0'], 'PATCH', '/api/v1/eventCheckIns/'.A::id('amyC'), 200, $checkIn, ['leftEarly' => false]],
            ['DELETE', self::person('amy').'/checkIns/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'], 'DELETE', '/api/v1/eventCheckIns/'.A::id('amyC'), 204, null, null],
            ['PUT', self::person('amy').'/noShow', [], 'PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/noShows/'.$meeting, 200, $registrant, null],
            ['DELETE', self::person('amy').'/noShow', [], 'DELETE', '/api/v1/eventRegistrations/'.A::id('amy').'/noShows/'.$meeting, 200, $registrant, null],
            ['PUT', self::person('amy').'/completion', ['etag' => ''], 'PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/completion', 200, $registrant, ['status' => 'completed']],
            ['DELETE', self::person('amy').'/completion', ['etag' => ''], 'DELETE', '/api/v1/eventRegistrations/'.A::id('amy').'/completion', 200, $registrant, null],
        ];
        foreach ($marks as [$method, $address, $input, $apiMethod, $apiPath, $status, $answer, $body]) {
            $this->api->answer($apiMethod, $apiPath, $status, $answer);

            $this->from(self::card())->call($method, $address, $input)->assertRedirect(self::card());

            $calls = $this->api->callsTo($apiMethod, $apiPath);
            $this->assertSame($body, $calls[count($calls) - 1]['body'], $method.' '.$address);
        }
        $this->assertSame(str_repeat('a', 32), $this->api->callsTo('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns')[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_class_of_several_meetings_chooses_todays_and_offers_each_by_date(): void
    {
        $this->signInTeaching();
        $event = self::taught(self::CLASS_WORD, 'Woodshop series', $this->now->modify('-7 days')->setTime(18, 0), 3);
        $this->scriptRoster($event, [self::registrant('amy', 'Amy Arrived')]);

        $page = $this->get('/portal/teaching/'.A::id(self::CLASS_WORD))->assertOk();

        $page->assertSeeTextInOrder([$this->now->modify('-7 days')->format('D j M'), $this->now->format('D j M'), $this->now->modify('+7 days')->format('D j M')]);
        $this->assertMatchesRegularExpression('#href="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id(self::CLASS_WORD.'m1').'"\s+data-mh-target="[^"]*"\s+aria-current="true"#', (string) $page->getContent(), 'Today\'s meeting is the one chosen.');
        $this->assertSame(A::id(self::CLASS_WORD.'m1'), $this->api->callsTo('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns')[0]['query']['meetingId']);

        $this->get('/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id(self::CLASS_WORD.'m2'))->assertOk()
            ->assertSee('action="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id(self::CLASS_WORD.'m2').'/registrations/'.A::id('amy').'/checkIn"', false);
        $this->assertSame(A::id(self::CLASS_WORD.'m2'), $this->api->callsTo('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns')[1]['query']['meetingId']);
        $this->get('/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id('noSuchMeeting'))->assertNotFound();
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

    public function test_the_photo_is_passed_on_from_the_server_and_kept_by_no_shared_cache(): void
    {
        $this->signInTeaching();
        $this->api->answerFile('GET', '/api/v1/eventRegistrations/'.A::id('amy').'/photo', 'sample photo bytes', 'image/png', 'photo.png');

        $photo = $this->get('/portal/teaching/'.A::id(self::CLASS_WORD).'/registrations/'.A::id('amy').'/photo');

        $photo->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('Cache-Control', 'no-cache, private');
        $this->assertSame('sample photo bytes', $photo->getContent());
    }

    public function test_the_homes_roster_opens_the_class_taught_today_and_the_home_holds_no_card_of_it(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([$this->tonight()]));

        $page = $this->get('/portal')->assertOk();

        $page->assertDontSee('data-testid="teachingCard"', false)
            ->assertSee('<a class="mh-icon-tile" href="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'" data-testid="utilitiesRoster">', false);
        self::assertControlDisabled($page, 'utilitiesOrientation');
        $taught = [];
        foreach ($this->api->callsTo('GET', '/api/v1/events') as $call) {
            if (isset($call['query']['instructorId'])) {
                $taught[] = $call['query'];
            }
        }
        $this->assertCount(1, $taught, 'Roster costs the home one call.');
        $this->assertSame([$this->now->format('Y-m-d'), $this->now->format('Y-m-d')], [$taught[0]['from'], $taught[0]['until']], 'Roster reads today alone.');
    }

    public function test_roster_asks_which_class_where_the_person_teaches_more_than_one_today_in_the_order_of_the_page_of_classes(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([
            self::taught('overOpen', 'Past class to submit', $this->now->modify('-3 days')->setTime(18, 0)),
        ]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([
            self::taught('nextWeek', 'Laser cutting', $this->now->modify('+6 days')->setTime(18, 0)),
            $this->tonight(),
            self::taught('morning', 'Morning welding', $this->now->setTime(9, 0)),
        ]));

        $chooser = $this->get('/portal/teaching/roster');

        self::assertPortalPage($chooser);
        $chooser->assertSee('data-mh-modal-body data-mh-modal-title="Roster"', false)
            ->assertSeeTextInOrder(['Roster', 'Morning welding', 'Woodshop basics', $this->now->format('D j F').', 6:00 pm · Area one', '8 registered, 5 checked in', 'Laser cutting', 'Past class to submit'])
            ->assertSee('href="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'" data-testid="rosterChoice"', false)
            ->assertDontSeeText(PracticeClass::TITLE);
        // The list ahead is kept as the last answer, and holds two classes today.
        $this->get('/portal')->assertOk()
            ->assertSee('<a class="mh-icon-tile" href="http://localhost/portal/teaching/roster" data-mh-modal data-mh-page data-testid="utilitiesRoster">', false);
    }

    public function test_roster_with_no_class_today_asks_and_says_when_there_is_no_class_to_teach(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));

        $this->get('/portal')->assertOk()->assertSee('href="http://localhost/portal/teaching/roster" data-mh-modal data-mh-page data-testid="utilitiesRoster"', false);
        $this->get('/portal/teaching/roster')->assertOk()->assertSeeText('No classes to teach');
    }

    public function test_the_home_of_a_person_who_does_not_teach_asks_nothing_for_the_card(): void
    {
        $this->signInTeaching(false);

        $this->get('/portal')->assertOk()->assertDontSee('data-testid="teachingCard"', false)->assertDontSee('data-testid="utilitiesRoster"', false);

        $this->assertSame([], array_filter($this->api->callsTo('GET', '/api/v1/events'), static fn (array $call): bool => isset($call['query']['instructorId'])));
    }

    public function test_my_registrations_says_checked_in_completed_did_not_complete_and_no_show_where_the_registration_answers_them(): void
    {
        $this->signInTeaching(false);
        $registration = static fn (string $word, string $title, array $fields): array => [
            'id' => A::id($word),
            'etag' => '"rdc1f32cd6d1472a07098cdf4418e810c"', 'event' => ['id' => A::id($word.'Event'), 'etag' => '"r292c012f736a6fd09ef98b0a512a3693"', 'name' => $title], 'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => C::money(2000), 'invoiceId' => null, 'withoutCharge' => false, 'reason' => null, 'createdAt' => A::MOMENT,
            'confirmedAt' => null, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'eventStartsAt' => null, 'mayCancelUntil' => null, 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'heldUp' => [], 'noShow' => null, 'passIssuedAt' => null,
            'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null, ...$fields,
        ];
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([
            $registration('came', 'A class attended', ['checkedInAt' => $this->now->setTime(18, 2)->format(C::MOMENT), 'attendance' => 'attended', 'completedAt' => A::MOMENT]),
            $registration('missed', 'A class missed', ['attendance' => 'noShow']),
            $registration('unfinished', 'A class not finished', ['attendance' => 'attended', 'notCompletedAt' => A::MOMENT]),
        ]));

        $this->get('/portal/registrations')->assertOk()
            ->assertSeeTextInOrder(['A class attended', 'Registered', 'Checked in 6:02 PM', 'Completed', 'A class missed', 'Registered', 'No-show', 'A class not finished', 'Did not complete']);
    }

    /**
     * The class most tests open, with guests: 8 registered bringing 4 guests, and 5 checked in bringing 2.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function tonightWithGuests(array $fields = []): array
    {
        $event = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), 1, true, ['registeredGuestCount' => 4, ...$fields]);
        $event['meetings'][0]['guestsCheckedInCount'] = 2;

        return $event;
    }

    /**
     * The roster with Amy checked in with two of her three guests here, and Bob not here yet with one guest.
     *
     * @param  array<string, mixed>  $event  The class.
     */
    private function scriptGuests(array $event): void
    {
        $meeting = A::id(self::CLASS_WORD.'m0');
        $this->scriptRoster($event, [
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'guestCount' => 3]),
            self::registrant('bob', 'Bob Waiting', ['guestCount' => 1, 'hasPhoto' => true]),
        ], [self::checkIn('amy', 'Amy Arrived', $meeting, ['guestCount' => 3, 'guestsPresent' => 2])]);
    }

    /**
     * The part of the card's markup that is one group of the roster.
     *
     * @param  string  $html  The card.
     * @param  string  $group  The group's test id.
     */
    private static function groupOf(string $html, string $group): string
    {
        $start = strpos($html, 'data-testid="'.$group.'Group"');
        self::assertNotFalse($start, 'The card draws the group '.$group.'.');
        $end = strpos($html, '</section>', $start);
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    public function test_the_top_says_when_and_where_in_one_line_with_the_summary_then_scan_and_add_a_walk_in_and_then_the_names(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived'), self::registrant('bob', 'Bob Brown', ['guestCount' => 3])]);

        $page = $this->get(self::card())->assertOk();

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder(['Woodshop basics', $this->now->format('D j F').' · 6:00 pm to 8:00 pm · Area one', '0', 'of 2 here', '3 guests', 'Scan a code', 'Add a walk-in', 'Not here yet (2)', 'Amy Arrived', 'Bob Brown', 'with 3 guests']);
        $page->assertDontSeeText('Registered')->assertDontSee('data-testid="classFacts"', false);
        $page->assertSeeInOrder(['data-testid="classSummary"', 'data-testid="scanPanel"', 'data-testid="addWalkIn"', 'id="cardRoster"', 'data-testid="askForChange"'], false);
        $page->assertDontSee('data-testid="submitAttendance"', false);
    }

    public function test_the_roster_stands_in_groups_waiting_first_then_not_here_yet_then_here_each_row_with_one_button_and_more(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $this->scriptRoster($this->tonight(), [
            self::registrant('zed', 'Zed Waiting', ['etag' => '"r137e9c7fcb3442fc2b003edfa9ae6292"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'hasPhoto' => true]),
            self::registrant('bob', 'Bob Absent', ['noShowMeetingIds' => [$meeting]]),
            self::registrant('dan', 'Dan Unsigned', ['etag' => '"r137e9c7fcb3442fc2b003edfa9ae6292"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
            self::registrant('held', 'Held Unpaid', ['state' => 'awaitingPayment']),
        ], [
            self::checkIn('amy', 'Amy Arrived', $meeting, ['late' => true]),
            self::checkIn('zed', 'Zed Waiting', $meeting, ['etag' => '"rd7252b40d363aa8ec91184d36d25789b"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
        ]);

        $page = $this->get(self::card())->assertOk();
        $html = (string) $page->getContent();

        $page->assertSeeTextInOrder(['1', 'of 4 here', '1 waiting to sign', 'Waiting to sign (1)', 'Zed Waiting', 'Not here yet (2)', 'Bob Absent', 'No-show', 'Dan Unsigned', 'Not signed yet', 'Here (1)', 'Amy Arrived', 'Late']);
        $page->assertDontSeeText('Held Unpaid')->assertDontSeeText('Not checked in');
        $this->assertSame(2, substr_count(self::groupOf($html, 'notHereYet'), '>Check in<span'), 'Each person not here yet, a no-show too, has Check in.');
        $this->assertStringNotContainsString('<form', self::groupOf($html, 'here'), 'A person here has no button but More where the class grants nothing.');
        $this->assertStringContainsString('data-testid="rosterRowTime"', self::groupOf($html, 'here'));
        $this->assertSame(1, substr_count(self::groupOf($html, 'waiting'), '<form'), 'A person waiting has Show code to sign alone.');
        $this->assertStringContainsString('>Show code to sign<span', self::groupOf($html, 'waiting'));
        foreach (['zed', 'amy', 'bob', 'dan'] as $word) {
            $page->assertSee('href="'.self::person($word).'" data-mh-modal data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="rosterRowMore"', false);
        }
        $page->assertSee('src="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/registrations/'.A::id('amy').'/photo"', false);
        $this->assertSame($meeting, $this->api->callsTo('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns')[0]['query']['meetingId']);
    }

    public function test_a_check_in_on_the_name_says_so_and_a_person_with_something_to_sign_moves_to_wait_with_words_to_tell_them(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $waiting = self::checkIn('zed', 'Zed Waiting', $meeting, ['checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]);
        // Each route gives its answers in order and then keeps giving the last.
        $this->api->answer('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns', 201, self::checkIn('amy', 'Amy Arrived', $meeting));
        $this->api->answer('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns', 201, $waiting);
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended'])], [self::checkIn('amy', 'Amy Arrived', $meeting)]);
        $this->scriptRoster($this->tonight(), [self::registrant('zed', 'Zed Waiting', ['etag' => '"r137e9c7fcb3442fc2b003edfa9ae6292"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]])], [$waiting]);
        // Once they sign on their phone, the server checks them in, and the next read of the card has them here.
        $this->scriptRoster($this->tonight(), [self::registrant('zed', 'Zed Waiting', ['attendance' => 'attended'])], [self::checkIn('zed', 'Zed Waiting', $meeting)]);

        $this->from(self::card())->post(self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::card());
        $this->get(self::card())->assertOk()->assertSee('data-testid="done"', false)->assertSeeTextInOrder(['Amy Arrived is checked in.', '1', 'of 1 here', 'Here (1)', 'Amy Arrived']);

        $this->from(self::card())->post(self::person('zed').'/checkIn', ['idempotencyKey' => str_repeat('b', 32)])->assertRedirect(self::card());
        $this->get(self::card())->assertOk()
            ->assertSeeTextInOrder(['Zed Waiting has arrived. They can\'t be checked in until they sign Liability agreement.', '1 waiting to sign', 'Waiting to sign (1)', 'Zed Waiting', 'Waiting to sign: Liability agreement', 'Ask them to sign it on their phone.'])
            ->assertDontSee('data-testid="notHereYetGroup"', false);

        $this->get(self::card())->assertOk()->assertSeeTextInOrder(['Here (1)', 'Zed Waiting'])->assertDontSeeText('Waiting to sign: Liability agreement');
    }

    public function test_more_opens_the_persons_sheet_with_the_rare_acts_for_their_state_each_sent_to_the_rows_own_routes(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $script = function () use ($meeting): void {
            $this->scriptRoster($this->tonightWithGuests(), [
                self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'guestCount' => 3]),
                self::registrant('bob', 'Bob Absent', ['noShowMeetingIds' => [$meeting]]),
                self::registrant('cat', 'Cat Coming'),
                self::registrant('zed', 'Zed Waiting', ['etag' => '"r137e9c7fcb3442fc2b003edfa9ae6292"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
            ], [
                self::checkIn('amy', 'Amy Arrived', $meeting, ['guestCount' => 3, 'guestsPresent' => 3, 'late' => false]),
                self::checkIn('zed', 'Zed Waiting', $meeting, ['etag' => '"rd7252b40d363aa8ec91184d36d25789b"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
            ]);
        };

        $script();
        $here = $this->get(self::person('amy'))->assertOk();
        $here->assertSee('data-mh-modal-body', false)->assertSeeTextInOrder(['Amy Arrived', 'Checked in 11:02.', 'Guests here: 3 of 3', 'Fewer', 'Late', 'Left early', 'Undo check-in', 'Close']);
        $here->assertSee('action="'.self::person('amy').'/checkIns/'.A::id('amyC').'"', false)->assertSee('name="guestsPresent" value="2"', false)->assertSee('name="late" value="1"', false)
            ->assertDontSee('data-testid="rosterSheetGuestsMore"', false)->assertDontSeeText('No-show');
        $here->assertSee('href="'.self::card().'" data-mh-modal-close', false);

        $script();
        $this->get(self::person('bob'))->assertOk()->assertSeeTextInOrder(['Bob Absent', 'No-show.', 'Undo no-show'])->assertSee('action="'.self::person('bob').'/noShow"', false)->assertSee('value="DELETE"', false);
        $script();
        $this->get(self::person('cat'))->assertOk()->assertSeeTextInOrder(['Cat Coming', 'Not here yet.', 'No-show'])->assertSee('value="PUT"', false)->assertDontSeeText('Undo');
        $script();
        $this->get(self::person('zed'))->assertOk()->assertSeeTextInOrder(['Zed Waiting', 'Waiting to sign: Liability agreement.', 'Undo'])->assertSee('action="'.self::person('zed').'/checkIns/'.A::id('zedC').'"', false)->assertDontSeeText('Late');
        $script();
        $this->get(self::person('noSuchPerson'))->assertNotFound();
    }

    public function test_late_closes_the_sheet_saying_so_fewer_guests_comes_back_to_the_sheet_and_a_refusal_on_the_sheet_comes_back_to_it(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $checkIn = self::checkIn('amy', 'Amy Arrived', $meeting, ['guestCount' => 3, 'guestsPresent' => 3]);
        $this->api->answer('PATCH', '/api/v1/eventCheckIns/'.A::id('amyC'), 200, $checkIn);
        $this->api->answer('PATCH', '/api/v1/eventCheckIns/'.A::id('amyC'), 200, $checkIn);

        $this->from(self::person('amy'))->patch(self::person('amy').'/checkIns/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'late' => '1', 'fromSheet' => '1'])->assertRedirect(self::card())
            ->assertSessionHas(AdminFeedback::DONE, 'Amy Arrived is marked late.');
        $this->from(self::person('amy'))->patch(self::person('amy').'/checkIns/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'guestsPresent' => '2', 'fromSheet' => '1'])->assertRedirect(self::person('amy'))
            ->assertSessionMissing(AdminFeedback::DONE);

        $calls = $this->api->callsTo('PATCH', '/api/v1/eventCheckIns/'.A::id('amyC'));
        $this->assertSame([['late' => true], ['guestsPresent' => 2]], array_map(static fn (array $call): mixed => $call['body'], $calls));

        $this->api->answer('PUT', '/api/v1/eventRegistrations/'.A::id('bob').'/noShows/'.$meeting, 409, A::refusal('attendanceSubmitted', 'This class\'s attendance is already submitted.'));
        $this->put(self::person('bob').'/noShow', ['fromSheet' => '1'])->assertRedirect(self::person('bob'));
        $this->scriptRoster($this->tonight(), [self::registrant('bob', 'Bob Absent')]);
        $this->get(self::person('bob'))->assertOk()->assertSee('data-testid="rosterSheetRefused"', false)->assertSeeTextInOrder(['Bob Absent', 'This class\'s attendance is already submitted.', 'No-show']);
    }

    public function test_mark_completed_is_each_here_rows_button_once_the_last_meeting_has_started_and_the_class_grants_a_certification(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $granted = [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'Router table']];
        $event = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), 1, true, ['grantedCertifications' => $granted]);
        $people = [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']), self::registrant('cat', 'Cat Completed', ['etag' => '"r5d395e3d6f537c018c803c83bf3b98e7"', 'attendance' => 'attended', 'completedAt' => A::MOMENT, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => $granted]), self::registrant('dan', 'Dan Coming')];
        $checkIns = [self::checkIn('amy', 'Amy Arrived', $meeting), self::checkIn('cat', 'Cat Completed', $meeting)];

        // Each route gives its answers in order and then keeps giving the last.
        $this->scriptRoster($event, $people, $checkIns);
        $this->scriptRoster($event, $people, $checkIns);
        $this->scriptRoster(self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), 1, true, ['grantedCertifications' => []]), $people, $checkIns);
        $this->get(self::card())->assertOk()->assertDontSeeText('Mark completed')->assertDontSee('data-testid="submitAttendance"', false);

        $this->travelTo($this->now->setTime(18, 30));
        $html = (string) $this->get(self::card())->assertOk()->assertSeeTextInOrder(['1 completed', 'Here (2)', 'Amy Arrived', 'Mark completed', 'Cat Completed', 'Completed', 'Submit attendance'])->getContent();
        $this->assertStringContainsString('<form method="post" action="'.self::person('amy').'/completion"', $html);
        $this->assertMatchesRegularExpression('#action="'.preg_quote(self::person('cat'), '#').'/completion"[^>]*>\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="_method" value="DELETE">\s*<input type="hidden" name="etag" value="'.preg_quote(e((string) $people[1]['etag']), '#').'">\s*<button type="submit" class="btn mh-btn--soft mh-roster__done" aria-pressed="true">#', $html, 'Completed is pressed, a press undoes it, and it carries the tag of the person\'s row of the roster.');
        $this->assertStringNotContainsString('Mark completed', self::groupOf($html, 'notHereYet'));

        $this->get(self::card())->assertOk()->assertDontSeeText('Mark completed')->assertSeeText('Submit attendance');
    }

    public function test_a_class_granting_two_certifications_asks_which_were_earned_sends_the_ones_ticked_and_names_them_after(): void
    {
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $granted = [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'Router table'], ['id' => A::id('saw'), 'etag' => '"r98f1733a8e92ec0ace5edbf87a755df0"', 'name' => 'Table saw']];
        $event = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), 1, true, ['grantedCertifications' => $granted]);
        $amy = self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']);
        $cat = self::registrant('cat', 'Cat Completed', ['attendance' => 'attended', 'completedAt' => A::MOMENT, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [$granted[1]]]);
        $this->scriptRoster($event, [$amy, $cat], [self::checkIn('amy', 'Amy Arrived', $meeting), self::checkIn('cat', 'Cat Completed', $meeting)]);

        $roster = $this->get(self::card())->assertOk();

        $roster->assertSee('<a class="btn btn-outline-primary" href="'.self::person('amy').'/completion" data-mh-modal data-mh-target="'.ShowTeachingCard::ROSTER.'">Mark completed', false);
        $roster->assertDontSee('<form method="post" action="'.self::person('amy').'/completion"', false);
        $roster->assertSeeTextInOrder(['Cat Completed', 'Table saw', 'Completed']);

        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD), 200, $event);
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/registrations', 200, A::list([$amy, $cat]));
        $form = $this->get(self::person('amy').'/completion')->assertOk();

        $form->assertSee('data-mh-modal-body', false)->assertSeeTextInOrder(['Mark completed', 'Amy Arrived', 'Router table', 'Table saw', 'Cancel', 'Mark completed']);
        $this->assertSame(2, substr_count((string) $form->getContent(), ' checked>'));

        $this->api->answer('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/completion', 200, $amy);
        $this->from(self::person('amy').'/completion')->put(self::person('amy').'/completion', ['etag' => '', 'certificationIds' => ['', A::id('saw')]])->assertRedirect(self::card());

        $this->assertSame(['status' => 'completed', 'certificationIds' => [A::id('saw')]], $this->api->callsTo('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/completion')[0]['body']);
    }

    public function test_a_refused_mark_is_shown_in_its_row_in_the_servers_words_with_the_roster_as_it_stands(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived')]);
        $this->api->answer('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/completion', 409, A::refusal('attendanceSubmitted', 'This class\'s attendance is already submitted.'));

        $this->from(self::card())->put(self::person('amy').'/completion', ['etag' => ''])->assertRedirect(self::card());

        $this->get(self::card())->assertOk()->assertSee('data-testid="rosterRowRefused"', false)
            ->assertSeeTextInOrder(['Not here yet (1)', 'Amy Arrived', 'This class\'s attendance is already submitted.']);
    }

    public function test_submit_attendance_counts_what_it_submits_and_comes_back_to_the_card_which_says_so_with_the_roster_in_words(): void
    {
        // The class's one meeting, this evening, has started, so its attendance can be submitted now.
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $people = [
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'completedAt' => A::MOMENT]),
            self::registrant('bob', 'Bob Arrived', ['attendance' => 'attended']),
            self::registrant('cat', 'Cat Absent'),
        ];
        $checkIns = [self::checkIn('amy', 'Amy Arrived', $meeting), self::checkIn('bob', 'Bob Arrived', $meeting)];
        $submitted = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), 1, false, ['attendanceSubmittedAt' => A::MOMENT]);
        // Each route gives its answers in order and then keeps giving the last: the card before, after, and once the roster is refused.
        $this->scriptRoster($this->tonight(), $people, $checkIns);
        $this->scriptRoster($submitted, $people, $checkIns);
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/registrations', 403, A::refusal('permissionMissing', 'You can\'t see this roster any more.'));

        $this->get(self::card())->assertOk()
            ->assertSeeTextInOrder(['Here (2)', 'Submit attendance', 'Submit attendance?', '2 checked in, 1 completed, 1 did not come.', 'Ask to move'])
            ->assertSee('action="'.self::card().'/attendanceSubmission"', false);

        $this->api->answer('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/submitAttendance', 200, $this->tonight());
        $this->post(self::card().'/attendanceSubmission', ['etag' => '"r651ecfa386656a77dbb83b11590b8f72"', 'idempotencyKey' => str_repeat('b', 32)])->assertRedirect(self::card());
        $this->assertSame(str_repeat('b', 32), $this->api->callsTo('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/submitAttendance')[0]['headers']['Idempotency-Key'] ?? null);

        $page = $this->get(self::card())->assertOk();
        $page->assertSee('data-testid="attendanceSubmitted"', false)->assertSeeTextInOrder(['Attendance submitted', '2 checked in, 1 completed, 1 did not come.', 'Here (2)', 'Amy Arrived', 'Completed', 'Bob Arrived', 'Did not come (1)', 'Cat Absent']);
        foreach (['data-testid="scanPanel"', 'data-testid="addWalkIn"', 'data-testid="submitAttendance"', 'data-testid="rosterRowMore"', '<button type="submit" class="btn btn-primary">Check in'] as $gone) {
            $page->assertDontSee($gone, false);
        }

        // Once the instructor's reach over the class has ended the server refuses its roster; the card still says it is submitted.
        $this->get(self::card())->assertOk()->assertSeeText('Attendance submitted')->assertDontSee('data-testid="rosterRefused"', false)->assertDontSeeText('No one is registered.');
    }

    public function test_submit_attendance_refused_stays_on_the_roster_with_the_servers_words_over_its_button(): void
    {
        // The class's one meeting, this evening, has started, so its attendance can be submitted now.
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $this->api->answer('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/submitAttendance', 422, A::refusal('requirementsNotMet', 'Amy Arrived is marked completed and has no ID check on record.'));

        $this->from(self::card())->post(self::card().'/attendanceSubmission', ['etag' => '"r651ecfa386656a77dbb83b11590b8f72"', 'idempotencyKey' => str_repeat('h', 32)])->assertRedirect(self::card());

        $this->scriptGuests($this->tonightWithGuests());
        $this->get(self::card())->assertOk()->assertSee('data-testid="submitRefused"', false)
            ->assertSeeTextInOrder(['Amy Arrived', 'Amy Arrived is marked completed and has no ID check on record.', 'Submit attendance']);
    }

    public function test_the_card_shows_nothing_of_an_id_check_and_its_forms_are_gone(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonightWithGuests(), [
            self::registrant('amy', 'Amy Arrived'),
            self::registrant('bob', 'Bob Waiting'),
        ]);

        $page = $this->get(self::card())->assertOk();

        $page->assertSeeText('Amy Arrived')->assertDontSeeText('ID')->assertDontSeeText('Photo')->assertDontSee('camera.js', false)->assertDontSee('/identityCheck', false)->assertDontSee('/privatePhoto', false);
        $this->get(self::person('amy').'/identityCheck')->assertNotFound();
        $this->get(self::person('amy').'/privatePhoto')->assertNotFound();
    }

    public function test_the_summary_counts_the_guests_coming_and_then_those_here_and_the_rows_say_theirs(): void
    {
        $this->signInTeaching();
        // Each route gives its answers in order and then keeps giving the last.
        $this->scriptGuests($this->tonightWithGuests());
        $this->scriptRoster($this->tonightWithGuests(), [self::registrant('bob', 'Bob Waiting', ['guestCount' => 3])]);
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived')]);

        $page = $this->get(self::card())->assertOk();

        $page->assertSeeTextInOrder(['1', 'of 2 here', '2 guests here', 'Not here yet (1)', 'Bob Waiting', 'with 1 guest', 'Here (1)', 'Amy Arrived', '2 of 3 guests here']);
        $this->get(self::card())->assertOk()->assertSeeTextInOrder(['0', 'of 1 here', '3 guests', 'with 3 guests'])->assertDontSeeText('guests here');
        $this->get(self::card())->assertOk()->assertDontSeeText('guest');
    }

    public function test_the_list_says_the_guests_apart_for_a_class_that_brings_any(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([$this->tonightWithGuests()]));

        $this->get('/portal/classes')->assertOk()->assertSeeText('8 registered and 4 guests, 5 checked in and 2 guests');
    }

    public function test_no_guest_button_once_attendance_is_submitted(): void
    {
        $this->signInTeaching();
        $this->scriptGuests($this->tonightWithGuests(['attendanceSubmittedAt' => A::MOMENT]));

        $this->get(self::person('amy'))->assertOk()->assertSeeText('Late')->assertDontSee('name="guestsPresent"', false);
    }

    public function test_the_card_and_the_sheet_leave_out_no_control_for_want_of_a_permission_the_person_holds(): void
    {
        $script = function (): void {
            $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
            $this->scriptGuests($this->tonightWithGuests());
        };

        $this->assertControlsDisabledNotLeftOut(self::card(), [], $script);
        $this->assertControlsDisabledNotLeftOut(self::person('amy'), [], $script);
    }

    public function test_where_the_class_says_the_person_may_not_take_its_attendance_each_control_of_the_card_and_the_sheet_is_drawn_disabled(): void
    {
        // The class's one meeting has started, so Submit attendance stands, and it grants a certification, so Amy, here, has Mark completed.
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $script = function (bool $mayTake) use ($meeting): void {
            $event = $this->tonightWithGuests(['grantedCertifications' => [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'Router table']]]);
            $event['yours']['mayTakeAttendance'] = $mayTake;
            $event['yours']['maySubmitAttendance'] = $mayTake;
            $this->scriptRoster($event, [
                self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'guestCount' => 3]),
                self::registrant('bob', 'Bob Coming', ['guestCount' => 1]),
                self::registrant('zed', 'Zed Waiting', ['etag' => '"r137e9c7fcb3442fc2b003edfa9ae6292"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
            ], [
                self::checkIn('amy', 'Amy Arrived', $meeting, ['guestCount' => 3, 'guestsPresent' => 2]),
                self::checkIn('zed', 'Zed Waiting', $meeting, ['etag' => '"rd7252b40d363aa8ec91184d36d25789b"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
            ]);
        };
        $drawn = static function (\Closure $get) use ($script): array {
            $pages = [];
            foreach ([true, false] as $mayTake) {
                $script($mayTake);
                $pages[] = (string) $get()->assertOk()->getContent();
            }

            return $pages;
        };

        [$all, $fewer] = $drawn(fn (): TestResponse => $this->get(self::card()));
        $this->assertSame([], self::controlsLeftOut($all, $fewer), 'Each control of the card is drawn, disabled, for a person who may not take the attendance.');
        $script(false);
        $card = $this->get(self::card())->assertOk();
        foreach (['scanPanelButton', 'addWalkIn', 'submitBox', 'rosterRowCheckIn', 'rosterRowCompletion', 'rosterRowSigningCode'] as $testid) {
            self::assertControlDisabled($card, $testid);
        }
        $card->assertSee('href="'.self::person('amy').'" data-mh-modal data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="rosterRowMore"', false)
            ->assertDontSee('class="mh-roster__form"', false)->assertDontSee('/assets/portal/scan.js', false);
        $html = (string) $card->getContent();
        foreach (['cardScan' => 'scanPanelButton', 'cardCodes' => 'addWalkIn', 'cardSubmit' => 'submitBox', 'cardRoster' => 'rosterRowCheckIn'] as $part => $testid) {
            $this->assertMatchesRegularExpression('#<button type="button"[^>]*\sdisabled[^>]*data-testid="'.$testid.'"#', InPlace::part($html, $part), 'Drawn disabled inside the part a press redraws: '.$testid.'.');
        }

        [$all, $fewer] = $drawn(fn (): TestResponse => $this->get(self::person('amy')));
        $this->assertSame([], self::controlsLeftOut($all, $fewer), 'Each act of the sheet is drawn, disabled, for a person who may not take the attendance.');
        $script(false);
        $sheet = $this->get(self::person('amy'))->assertOk();
        foreach (['rosterSheetGuestsFewer', 'rosterSheetGuestsMore', 'rosterSheetLate', 'rosterSheetLeftEarly', 'rosterSheetUndoCheckIn', 'rosterSheetNotCompleted'] as $testid) {
            self::assertControlDisabled($sheet, $testid);
        }
        $sheet->assertDontSee('name="fromSheet"', false);
    }

    public function test_where_the_class_says_the_person_may_take_its_attendance_and_not_submit_it_submit_attendance_is_drawn_disabled(): void
    {
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $event = $this->tonightWithGuests();
        $event['yours']['maySubmitAttendance'] = false;
        $this->scriptRoster($event, [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended'])], [self::checkIn('amy', 'Amy Arrived', A::id(self::CLASS_WORD.'m0'))]);

        $card = $this->get(self::card())->assertOk();

        self::assertControlDisabled($card, 'submitBox');
        $this->assertDoesNotMatchRegularExpression('#<button type="button"[^>]*\sdisabled[^>]*data-testid="scanPanelButton"#', (string) $card->getContent(), 'Taking the attendance is still offered.');
    }

    public function test_a_check_in_in_place_redraws_the_roster_with_its_summary_and_says_so_with_the_name(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $this->api->answer('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns', 201, self::checkIn('amy', 'Amy Arrived', $meeting));
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']), self::registrant('bob', 'Bob Coming')], [self::checkIn('amy', 'Amy Arrived', $meeting)]);

        $this->call('POST', self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowTeachingCard::ROSTER, self::card()))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::ROSTER))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowTeachingCard::ROSTER);
        $this->assertMatchesRegularExpression('#Not here yet \(1\).*id="rosterRow-'.A::id('bob').'".*Here \(1\).*id="rosterRow-'.A::id('amy').'"#s', $parts['cardRoster'], 'The row stands under Here, by its id.');
        $this->assertMatchesRegularExpression('#<span class="mh-teach__count">1</span> of 2 here#', $parts['cardFacts']);
        $this->assertStringContainsString('<div class="alert alert-success" role="status" data-mh-notice data-testid="done">Amy Arrived is checked in.</div>', $html);
        $this->assertStringContainsString('data-mh-target="'.ShowTeachingCard::ROSTER.'"', $parts['cardRoster'], 'Bob\'s Check in names the same parts.');
    }

    public function test_a_press_from_the_classs_own_address_comes_back_to_it_and_one_from_elsewhere_to_the_meetings(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $class = 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD);
        $this->api->fallback('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns', 201, self::checkIn('amy', 'Amy Arrived', $meeting));

        $this->call('POST', self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowTeachingCard::ROSTER, $class))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $class);
        $this->from($class)->post(self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('b', 32)])->assertRedirect($class);
        $this->from('http://localhost/portal/classes')->post(self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('c', 32)])->assertRedirect(self::card());
        $this->from('http://elsewhere.example/portal/teaching/'.A::id(self::CLASS_WORD))->post(self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('d', 32)])->assertRedirect(self::card());
    }

    public function test_a_refused_mark_in_place_is_drawn_in_its_row_inside_the_roster(): void
    {
        $this->signInTeaching();
        $this->api->answer('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns', 409, A::refusal('attendanceSubmitted', 'This class\'s attendance is already submitted.'));
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived'), self::registrant('bob', 'Bob Coming')]);

        $this->call('POST', self::person('amy').'/checkIn', ['idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowTeachingCard::ROSTER, self::card()))
            ->assertRedirect(self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::ROSTER))->assertOk()->getContent();

        $roster = InPlace::part($html, 'cardRoster');
        $this->assertMatchesRegularExpression('#id="rosterRow-'.A::id('amy').'".*?data-testid="rosterRowRefused">.*?This class\'s attendance is already submitted\..*?</li>#s', $roster, 'The refusal stands in Amy\'s row.');
        $this->assertSame(1, substr_count($html, e('This class\'s attendance is already submitted.')), 'Nowhere else.');
        $this->assertStringNotContainsString('data-mh-notice', $roster);
    }

    public function test_late_from_the_sheet_closes_it_into_the_roster_redrawn_and_says_so(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $late = self::checkIn('amy', 'Amy Arrived', $meeting, ['late' => true]);
        $this->api->answer('PATCH', '/api/v1/eventCheckIns/'.A::id('amyC'), 200, $late);
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended'])], [$late]);

        $this->call('PATCH', self::person('amy').'/checkIns/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'late' => '1', 'fromSheet' => '1'], [], [], InPlace::fromModal(self::card()))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::ROSTER))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="rosterRow-'.A::id('amy').'".*?<span class="mh-roster__mark">Late</span>#s', InPlace::part($html, 'cardRoster'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Amy Arrived is marked late.</div>', $html);
    }

    public function test_the_guests_steps_keep_the_sheet_open_and_redraw_its_count(): void
    {
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $two = self::checkIn('amy', 'Amy Arrived', $meeting, ['guestCount' => 3, 'guestsPresent' => 2]);
        $this->api->answer('PATCH', '/api/v1/eventCheckIns/'.A::id('amyC'), 200, $two);
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'guestCount' => 3])], [$two]);

        $this->call('PATCH', self::person('amy').'/checkIns/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'guestsPresent' => '2', 'fromSheet' => '1'], [], [], InPlace::fromModal(self::card()))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::person('amy'));
        $sheet = (string) $this->get(self::person('amy'), ['MH-Modal' => '1'])->assertOk()->getContent();

        $this->assertStringContainsString('<span>Guests here: 2 of 3</span>', $sheet);
        $this->assertSame(2, substr_count($sheet, 'data-mh-step>'), 'Fewer and More are steps.');
        $this->assertStringNotContainsString('data-testid="done"', $sheet);
    }

    public function test_mark_completed_in_place_redraws_the_row_and_says_so(): void
    {
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $granted = [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'Router table']];
        $event = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), 1, true, ['grantedCertifications' => $granted]);
        $done = self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'completedAt' => A::MOMENT, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => $granted]);
        $this->api->answer('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/completion', 200, $done);
        $this->scriptRoster($event, [$done], [self::checkIn('amy', 'Amy Arrived', $meeting)]);

        $this->call('PUT', self::person('amy').'/completion', ['etag' => ''], [], [], InPlace::pressed(ShowTeachingCard::ROSTER, self::card()))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::ROSTER))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="rosterRow-'.A::id('amy').'".*?aria-pressed="true">.*?Completed#s', InPlace::part($html, 'cardRoster'));
        $this->assertStringContainsString('1 completed', InPlace::part($html, 'cardFacts'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Amy Arrived is marked completed.</div>', $html);
    }

    public function test_submit_attendance_in_place_redraws_the_whole_card_as_submitted_and_says_so(): void
    {
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $people = [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']), self::registrant('cat', 'Cat Absent')];
        $submitted = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), 1, true, ['attendanceSubmittedAt' => A::MOMENT]);
        $this->api->answer('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/submitAttendance', 200, $submitted);
        $this->scriptRoster($submitted, $people, [self::checkIn('amy', 'Amy Arrived', $meeting)]);

        $this->call('POST', self::card().'/attendanceSubmission', ['etag' => '"r651ecfa386656a77dbb83b11590b8f72"', 'idempotencyKey' => str_repeat('b', 32)], [], [], InPlace::pressed(ShowTeachingCard::WHOLE, self::card()))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::WHOLE))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowTeachingCard::WHOLE);
        $this->assertStringContainsString('Attendance submitted', $parts['cardFacts']);
        $this->assertStringContainsString('Did not come (1)', $parts['cardRoster']);
        foreach (['cardScan', 'cardSubmit', 'cardTime'] as $emptied) {
            $this->assertStringNotContainsString('<button', $parts[$emptied], $emptied.' offers nothing more.');
        }
        $this->assertStringContainsString('data-mh-notice data-testid="done">Attendance submitted</div>', $html);
    }

    public function test_edit_the_course_opens_its_page_for_a_listed_instructor_and_is_drawn_disabled_for_one_not_on_the_list(): void
    {
        $this->signInTeaching();
        $event = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0));
        $this->scriptRoster($event, []);
        $this->api->answer('GET', '/api/v1/courses/'.A::id('course'), 200, CourseAnswers::course('course', ['yours' => CourseAnswers::yoursAsInstructor()]));

        $listed = (string) $this->get('/portal/teaching/'.A::id(self::CLASS_WORD))->assertOk()->getContent();
        $this->drawAfresh();
        $this->signInTeaching();
        $this->scriptRoster($event, []);
        $notListed = $this->get('/portal/teaching/'.A::id(self::CLASS_WORD))->assertOk();

        $this->assertStringContainsString('href="http://localhost/portal/teaching/courses/'.A::id('course').'/text?eventId='.A::id(self::CLASS_WORD).'" data-mh-modal data-mh-target="'.ShowTeachingCard::FOOT.'" data-testid="editCourse">Edit the course</a>', $listed);
        $button = HTMLDocument::createFromString((string) $notListed->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="editCourse"]');
        $this->assertNotNull($button);
        $this->assertSame('BUTTON', $button->tagName);
        $this->assertTrue($button->hasAttribute('disabled'));
        $this->assertSame(ShowCourseText::ONLY_INSTRUCTORS, $button->getAttribute('title'));
    }

    public function test_did_not_complete_opens_its_form_from_the_sheet_and_sends_the_note(): void
    {
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $granted = [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'Router table']];
        $event = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), 1, true, ['grantedCertifications' => $granted]);
        $amy = self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']);
        $this->scriptRoster($event, [$amy], [self::checkIn('amy', 'Amy Arrived', $meeting)]);

        $this->get(self::person('amy'))->assertOk()
            ->assertSee('href="'.self::person('amy').'/didNotComplete" data-mh-modal data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="rosterSheetNotCompleted">Did not complete</a>', false);
        $this->get(self::person('amy').'/didNotComplete')->assertOk()
            ->assertSee('data-mh-modal-body', false)->assertSeeTextInOrder(['Did not complete', 'Amy Arrived', 'Note for whoever teaches them next: why, and what is left to do', 'Cancel', 'Save']);

        $this->api->answer('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/completion', 200, ['etag' => '"r5f90c9eaabb53a01b0082e82f7993458"', ...$amy, 'notCompletedAt' => A::MOMENT, 'completionNote' => 'Needs the router part again.']);
        $this->from(self::person('amy').'/didNotComplete')->put(self::person('amy').'/didNotComplete', ['etag' => '"rdc1f32cd6d1472a07098cdf4418e810c"', 'note' => 'Needs the router part again.'])
            ->assertRedirect(self::card())->assertSessionHas(AdminFeedback::DONE, 'Amy Arrived is marked as not completing the class.');

        $this->assertSame(['status' => 'incomplete', 'note' => 'Needs the router part again.'], $this->api->callsTo('PUT', '/api/v1/eventRegistrations/'.A::id('amy').'/completion')[0]['body']);
    }

    public function test_a_person_marked_did_not_complete_reads_so_on_the_row_with_the_note_and_undo_on_the_sheet_and_an_earlier_note_shows_on_a_later_class(): void
    {
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $meeting = A::id(self::CLASS_WORD.'m0');
        $granted = [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'Router table']];
        $event = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), 1, true, ['grantedCertifications' => $granted]);
        $earlier = ['event' => ['id' => A::id('earlierClass'), 'etag' => '"r2ae9fdeec76eaae25a88f428cc7e582b"', 'name' => 'Woodshop basics'], 'endsAt' => $this->now->subDays(14)->setTime(21, 0)->format(C::MOMENT), 'note' => 'Left before the router practice.'];
        $people = [
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'notCompletedAt' => $this->now->setTime(18, 20)->format(C::MOMENT), 'completionNote' => 'Needs the router part again.']),
            self::registrant('bob', 'Bob Back', ['attendance' => 'attended', 'notCompletedBefore' => $earlier]),
        ];
        $checkIns = [self::checkIn('amy', 'Amy Arrived', $meeting), self::checkIn('bob', 'Bob Back', $meeting)];

        $this->scriptRoster($event, $people, $checkIns);
        $this->get(self::card())->assertOk()->assertSeeTextInOrder(['Amy Arrived', 'Did not complete', 'Mark completed', 'Bob Back', 'Did not complete before', 'Mark completed']);

        $this->scriptRoster($event, $people, $checkIns);
        $amy = $this->get(self::person('amy'))->assertOk()->assertSeeTextInOrder(['Amy Arrived', 'Did not complete '.$this->now->format('D j M').': Needs the router part again.', 'Undo Did not complete']);
        $amy->assertSee('name="undoing" value="notCompleted"', false)->assertDontSee('data-testid="rosterSheetNotCompleted"', false);
        $this->scriptRoster($event, $people, $checkIns);
        $this->get(self::person('bob'))->assertOk()->assertSeeText('Did not complete Woodshop basics, '.$this->now->subDays(14)->format('D j M Y').': Left before the router practice.');

        $this->api->answer('DELETE', '/api/v1/eventRegistrations/'.A::id('amy').'/completion', 200, ['etag' => '"rca63e16d80e69da21164d86e1fc4eb35"', ...$people[0], 'notCompletedAt' => null, 'completionNote' => null]);
        $this->from(self::person('amy'))->delete(self::person('amy').'/completion', ['etag' => '"rdc1f32cd6d1472a07098cdf4418e810c"', 'undoing' => 'notCompleted', 'fromSheet' => '1'])
            ->assertRedirect(self::card())->assertSessionHas(AdminFeedback::DONE, 'Amy Arrived is no longer marked as not completing the class.');
    }
}
