<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\ShowProgramText;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Services\Sessions\RosterReader;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Tests\Support\Admin\ContractAnswers;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;
use Tests\Support\ProgramAnswers;
use Tests\Support\RosterAnswers;

/**
 * Teaching on the member's side, with the client faked: the menu's entry for everyone signed in, the list of classes
 * today's first, the card in the order an instructor works with its groups and each row's one button, the person's
 * sheet that More opens, Mark completed once the class has started, the card once submitted, each mark's call and where
 * it comes back to, the lead to the second factor, the card on the home, Roster in the home's Utilities card, and the
 * card showing nothing of an ID check (POR-12, POR-22, EVT-9, EVT-10, EVT-11, AGR-6).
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
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkInTablets', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 404, A::refusal('notFound', 'This was not found.'));
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/signatureRequests', 200, A::list([]));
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
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => $teaching, 'rolePowersLive' => $live] + A::currentToken($this->personId, $this->signInSessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * A class the person teaches, as listSessions and readSession answer it to them, with check-in open from eight
     * hours before it starts, as an organization that opens it all day sets it, so the card stands at the door
     * from the test's noon on.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  \DateTimeImmutable  $starts  When it starts.
     * @param  bool  $mayTake  Whether the server lets the person take its attendance.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function taught(string $word, string $title, \DateTimeImmutable $starts, bool $mayTake = true, array $fields = []): array
    {
        $session = C::session($word, $title, $starts, [
            'etag' => '"r2f8d90258c69986c40b60fe34292b959"',
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => $mayTake, 'maySubmitAttendance' => $mayTake],
            'instructors' => [['id' => A::id('signedIn'), 'etag' => '"r0ad600f284e24ff14fdd05e69b2a7859"', 'name' => 'Sample Member', 'photoUrl' => null]],
            'checkInOpensAt' => $starts->modify('-8 hours')->format(C::MOMENT),
        ]);
        if ($mayTake) {
            $session = [...$session, 'registeredCount' => 8, 'checkedInCount' => 5, 'noShowCount' => 1];
        }

        return ['etag' => '"r2ae9fdeec76eaae25a88f428cc7e582b"', ...$session, ...$fields];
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
            'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkIn' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false, ...$fields,
        ];
    }

    /**
     * A check-in as the roster lists it.
     *
     * @param  string  $registrationWord  Its registration's word.
     * @param  string  $name  The person's name.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function checkIn(string $registrationWord, string $name, array $fields = []): array
    {
        $at = CarbonImmutable::now('UTC')->setTime(11, 2)->format(C::MOMENT);

        return [
            'id' => A::id($registrationWord.'C'),
            'etag' => '"r733e82b222b85742d03e1ca3e5a16f23"', 'registrationId' => A::id($registrationWord), 'person' => ['id' => A::id($registrationWord.'P'), 'etag' => '"r88eeeb9d1ea60f7469142ec66ecaa4b3"', 'name' => $name],
            'guestCount' => 0, 'guestsPresent' => 0, 'arrivedAt' => $at, 'checkedInAt' => $at, 'toSign' => [], 'late' => false, 'leftEarly' => false, 'credentialType' => null, ...$fields,
        ];
    }

    /**
     * Script the class's roster: the class, and its registrations, each with its check-in.
     *
     * @param  array<string, mixed>  $session  The class.
     * @param  list<array<string, mixed>>  $registrants  Its registrations.
     * @param  list<array<string, mixed>>  $checkIns  Its check-ins.
     */
    private function scriptRoster(array $session, array $registrants, array $checkIns = []): void
    {
        $id = (string) $session['id'];
        $this->api->respond('GET', '/api/v1/sessions/'.$id, 200, $session);
        $this->api->respond('GET', '/api/v1/sessions/'.$id.'/registrations', 200, A::list(RosterAnswers::withCheckIns($registrants, $checkIns)));
    }

    /**
     * The class most tests open: this evening.
     *
     * @return array<string, mixed>
     */
    private function tonight(): array
    {
        return self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0));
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
     * @param  string  $registrationWord  The registration's word.
     */
    private static function person(string $registrationWord): string
    {
        return self::card().'/registrations/'.A::id($registrationWord);
    }

    public function test_the_menu_offers_teaching_right_after_classes_and_marks_it_on_the_teaching_page(): void
    {
        $this->signInTeaching(false);

        $bar = self::barOf($this->get('/portal'));
        $this->assertMatchesRegularExpression('#<span class="nav-link-title">Classes</span>.*?href="http://localhost/portal/teaching"\s*><span class="nav-link-title">Teaching</span>.*?<span class="nav-link-title">Registrations</span>#s', $bar);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $page = $this->get('/portal/teaching');
        self::assertPortalPage($page);
        $this->assertMatchesRegularExpression('#href="http://localhost/portal/teaching"\s+aria-current="page"\s*><span class="nav-link-title">Teaching</span>#', self::barOf($page));
        $this->assertDoesNotMatchRegularExpression('#href="http://localhost/portal/classes"\s+aria-current="page"#', self::barOf($page));
    }

    public function test_classes_is_marked_in_the_menu_on_its_own_page(): void
    {
        $this->signInTeaching();
        $page = $this->get('/portal/classes');

        self::assertPortalPage($page);
        $this->assertMatchesRegularExpression('#href="http://localhost/portal/classes"\s+aria-current="page"\s*><span class="nav-link-title">Classes</span>#', self::barOf($page));
    }

    public function test_a_classs_roster_marks_teaching_in_the_menu_and_its_back_link_names_teaching(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived')]);
        $card = $this->get(self::card())->assertOk();
        $this->assertMatchesRegularExpression('#href="http://localhost/portal/teaching"\s+aria-current="page"\s*><span class="nav-link-title">Teaching</span>#', self::barOf($card));
        $this->assertMatchesRegularExpression('#<a class="mh-page-header__back" href="http://localhost/portal/teaching">.*?</svg>\s*Teaching</a>#s', (string) $card->getContent());
    }

    public function test_the_list_shows_todays_class_first_then_by_the_next_to_start_and_keeps_a_class_over_until_its_attendance_is_submitted(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([
            self::taught('overOpen', 'Past class to submit', $this->now->modify('-3 days')->setTime(18, 0)),
            self::taught('overDone', 'Past class submitted', $this->now->modify('-4 days')->setTime(18, 0), false),
        ]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([
            self::taught('nextWeek', 'Laser cutting', $this->now->modify('+6 days')->setTime(18, 0)),
            $this->tonight(),
            self::taught('elsewhere', 'Taught elsewhere', $this->now->modify('+2 days'), false, ['registration' => 'none']),
        ]));

        $page = $this->get('/portal/teaching');

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder(['Woodshop basics', $this->now->format('D j F').', 6:00 pm · Area one', '8 registered, 5 checked in', 'Laser cutting', 'Past class to submit']);
        $page->assertDontSeeText('Past class submitted')->assertDontSeeText('Taught elsewhere');
        $page->assertSee('href="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'"', false);
        $calls = $this->api->callsTo('GET', '/api/v1/sessions');
        $this->assertCount(2, $calls);
        $this->assertSame(A::id('signedIn'), $calls[0]['query']['instructorId']);
        $this->assertSame([$this->now->modify('-92 days')->format('Y-m-d'), $this->now->modify('-1 day')->format('Y-m-d')], [$calls[0]['query']['from'], $calls[0]['query']['until']]);
        $this->assertSame([$this->now->format('Y-m-d'), $this->now->modify('+92 days')->format('Y-m-d')], [$calls[1]['query']['from'], $calls[1]['query']['until']]);
    }

    public function test_an_instructor_whose_role_reads_every_event_has_the_list_read_in_one_span_back_and_ahead(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->signInSessionId, ['events.session.view'], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([self::taught('nextWeek', 'Laser cutting', $this->now->modify('+6 days')->setTime(18, 0))]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));

        $this->get('/portal/teaching')->assertOk()->assertSeeText('Laser cutting');

        $spans = [];
        foreach ($this->api->callsTo('GET', '/api/v1/sessions') as $call) {
            if (isset($call['query']['instructorId'], $call['query']['from'])) {
                $spans[] = [$call['query']['from'], $call['query']['until'] ?? null];
            }
        }
        $this->assertSame([[$this->now->modify('-92 days')->format('Y-m-d'), $this->now->modify('+92 days')->format('Y-m-d')]], $spans, 'The server holds such a caller to no most days, so one call reads both spans.');
    }

    public function test_with_no_class_and_no_practice_class_the_list_says_so(): void
    {
        $this->signInTeaching(false);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([[
            'id' => A::id('wood'),
            'etag' => '"r8240fc8ef7454fab03d501c4b47eea88"', 'name' => 'Woodshop basics', 'description' => "A sample program.\n", 'pricingLevels' => PricingLevelAnswers::one(null, null, null),
            'lengthSeconds' => 7200, 'seats' => 6, 'categories' => [],
            'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'descriptionText' => '', 'type' => 'class', 'agreementsAsked' => true, 'registration' => 'here', 'effectiveTerms' => ['registrationClosesSecondsBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false], 'sessionReviewPictures' => [], 'grantedCertifications' => [], 'refreshedCertifications' => [], 'requiredCertifications' => [],
            'rosterType' => 'standard', 'rosterTypeDeclared' => true, 'itemIds' => [], 'keepsMaterialsFee' => false, 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [], 'needsMoreInstructors' => false,
            'yours' => ['sessionRequest' => null, 'mayRequest' => false, 'missing' => null, 'instructor' => ['active' => true], 'instructorApplication' => null, 'mayApply' => false], 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ]]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/teachingOffers', 200, A::list([]));

        $this->get('/portal/teaching')->assertOk()->assertSee('data-testid="nothingToTeach"', false)->assertSeeText('No sessions to teach');
    }

    public function test_each_mark_calls_its_one_operation_and_comes_back_to_the_roster(): void
    {
        $this->signInTeaching();
        $registrant = self::registrant('amy', 'Amy Arrived');
        $checkIn = self::checkIn('amy', 'Amy Arrived');
        $marks = [
            ['POST', self::person('amy').'/check-in', ['idempotencyKey' => str_repeat('a', 32)], 'POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkIns', 201, $checkIn, ['registrationId' => A::id('amy')]],
            ['PATCH', self::person('amy').'/check-ins/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'late' => '1'], 'PATCH', '/api/v1/checkIns/'.A::id('amyC'), 200, $checkIn, ['late' => true]],
            ['PATCH', self::person('amy').'/check-ins/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'leftEarly' => '0'], 'PATCH', '/api/v1/checkIns/'.A::id('amyC'), 200, $checkIn, ['leftEarly' => false]],
            ['DELETE', self::person('amy').'/check-ins/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'], 'DELETE', '/api/v1/checkIns/'.A::id('amyC'), 204, null, null],
            ['PUT', self::person('amy').'/no-show', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'], 'PUT', '/api/v1/registrations/'.A::id('amy').'/noShow', 200, $registrant, null],
            ['DELETE', self::person('amy').'/no-show', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'], 'DELETE', '/api/v1/registrations/'.A::id('amy').'/noShow', 200, $registrant, null],
            ['PUT', self::person('amy').'/completion', ['etag' => ''], 'PUT', '/api/v1/registrations/'.A::id('amy').'/completion', 200, $registrant, ['mark' => 'completed']],
            ['DELETE', self::person('amy').'/completion', ['etag' => ''], 'DELETE', '/api/v1/registrations/'.A::id('amy').'/completion', 200, $registrant, null],
        ];
        foreach ($marks as [$method, $address, $input, $apiMethod, $apiPath, $status, $answer, $body]) {
            $this->api->respond($apiMethod, $apiPath, $status, $answer);

            $this->from(self::card())->call($method, $address, $input)->assertRedirect(self::card());

            $calls = $this->api->callsTo($apiMethod, $apiPath);
            $this->assertSame($body, $calls[count($calls) - 1]['body'], $method.' '.$address);
        }
        foreach (['PUT', 'DELETE'] as $method) {
            $this->assertSame('"r0a0b0c0d0e0f00112233445566778899"', $this->api->callsTo($method, '/api/v1/registrations/'.A::id('amy').'/noShow')[0]['headers']['If-Match'] ?? null, $method.' no-show sends the row\'s tag.');
        }
        $this->assertSame(str_repeat('a', 32), $this->api->callsTo('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkIns')[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_roster_refused_for_the_second_factor_leads_to_giving_it_again(): void
    {
        $this->signInTeaching(true, false);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, ['etag' => '"r1964c36523436c541a5aad67009798cf"', ...self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), false), 'includable' => ['registrations', 'timeEntries', 'walkInCodes', 'signatureRequests'], 'includeWaiting' => ['registrations', 'timeEntries', 'walkInCodes', 'signatureRequests']]);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, ['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);

        $page = $this->get('/portal/teaching/'.A::id(self::CLASS_WORD))->assertOk();

        $page->assertSee('data-testid="rosterRefused"', false)->assertSeeText(RosterReader::SECOND_FACTOR)
            ->assertSee('data-testid="confirmDialog"', false)->assertSee('href="#confirmDialog"', false);
        $page->assertDontSee('data-testid="submitAttendance"', false);
    }

    public function test_a_mark_refused_for_the_second_factor_goes_back_to_the_roster_with_the_dialog(): void
    {
        $this->signInTeaching();
        $this->api->respond('PUT', '/api/v1/registrations/'.A::id('amy').'/noShow', 403, A::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, ['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);

        $this->from(self::card())->put(self::person('amy').'/no-show', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'])->assertRedirect(self::card());

        $this->assertIsArray(session(Reauthentications::DIALOG_KEY), 'The roster draws the dialog.');
    }

    public function test_the_homes_roster_opens_the_class_taught_today_and_the_home_holds_no_card_of_it(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([$this->tonight()]));

        $page = $this->get('/portal')->assertOk();

        $page->assertDontSee('data-testid="teachingCard"', false)
            ->assertSee('<a class="mh-icon-tile" href="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'" data-testid="utilitiesRoster">', false);
        self::assertControlDisabled($page, 'utilitiesOrientation');
        $taught = [];
        foreach ($this->api->callsTo('GET', '/api/v1/sessions') as $call) {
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
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([
            self::taught('overOpen', 'Past class to submit', $this->now->modify('-3 days')->setTime(18, 0)),
        ]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([
            C::practice($this->now->modify('-10 minutes')),
            self::taught('nextWeek', 'Laser cutting', $this->now->modify('+6 days')->setTime(18, 0)),
            $this->tonight(),
            self::taught('morning', 'Morning welding', $this->now->setTime(9, 0)),
        ]));

        $chooser = $this->get('/portal/teaching/roster');

        self::assertPortalPage($chooser);
        $chooser->assertSee('data-mh-modal-body data-mh-modal-title="Roster"', false)
            ->assertSeeTextInOrder(['Roster', 'Morning welding', 'Woodshop basics', $this->now->format('D j F').', 6:00 pm · Area one', '8 registered, 5 checked in', 'Laser cutting', 'Past class to submit', 'Practice class'])
            ->assertSee('href="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'" data-testid="rosterChoice"', false)
            ->assertSee('href="http://localhost/portal/teaching/'.C::PRACTICE.'" data-testid="rosterChoice"', false);
        // The list ahead is kept as the last answer, and holds two classes today and the practice class, which Roster does not count.
        $this->get('/portal')->assertOk()
            ->assertSee('<a class="mh-icon-tile" href="http://localhost/portal/teaching/roster" data-mh-modal data-mh-page data-testid="utilitiesRoster">', false);
    }

    public function test_roster_with_no_class_today_asks_and_says_when_there_is_no_class_to_teach(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));

        $this->get('/portal')->assertOk()->assertSee('href="http://localhost/portal/teaching/roster" data-mh-modal data-mh-page data-testid="utilitiesRoster"', false);
        $this->get('/portal/teaching/roster')->assertOk()->assertSeeText('No classes to teach');
    }

    public function test_the_home_of_a_person_who_does_not_teach_asks_nothing_for_the_card(): void
    {
        $this->signInTeaching(false);

        $this->get('/portal')->assertOk()->assertDontSee('data-testid="teachingCard"', false)->assertDontSee('data-testid="utilitiesRoster"', false);

        $this->assertSame([], array_filter($this->api->callsTo('GET', '/api/v1/sessions'), static fn (array $call): bool => isset($call['query']['instructorId'])));
    }

    public function test_my_registrations_says_checked_in_completed_did_not_complete_and_no_show_where_the_registration_answers_them(): void
    {
        $this->signInTeaching(false);
        $registration = static fn (string $word, string $title, array $fields): array => [
            'id' => A::id($word),
            'etag' => '"rdc1f32cd6d1472a07098cdf4418e810c"', 'session' => ['id' => A::id($word.'Event'), 'etag' => '"r292c012f736a6fd09ef98b0a512a3693"', 'name' => $title], 'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => C::money(2000), 'invoiceId' => null, 'withoutCharge' => false, 'reason' => null, 'createdAt' => A::MOMENT,
            'confirmedAt' => null, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'sessionReview' => null, 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'sessionStartsAt' => A::MOMENT, 'mayCancelUntil' => A::MOMENT, 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'passIssuedAt' => null,
            'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null, ...$fields,
        ];
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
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
        $session = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), true, ['registeredGuestCount' => 4, ...$fields]);
        $session['guestsCheckedInCount'] = 2;

        return $session;
    }

    /**
     * The roster with Amy checked in with two of her three guests here, and Bob not here yet with one guest.
     *
     * @param  array<string, mixed>  $session  The class.
     */
    private function scriptGuests(array $session): void
    {
        $this->scriptRoster($session, [
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'guestCount' => 3]),
            self::registrant('bob', 'Bob Waiting', ['guestCount' => 1, 'photoUrl' => ContractAnswers::PHOTO_URL]),
        ], [self::checkIn('amy', 'Amy Arrived', ['guestCount' => 3, 'guestsPresent' => 2])]);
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
        $page->assertSeeTextInOrder(['Woodshop basics', $this->now->format('D j F').' · 6:00 pm to 8:00 pm · Area one', 'Check-in open · starts in 6 hours', '0', 'of 2 here', '3 guests', 'Scan', 'Walk-in', 'Not here yet (2)', 'Amy Arrived', 'Bob Brown', 'with 3 guests']);
        $page->assertDontSeeText('Registered')->assertDontSee('data-testid="classFacts"', false);
        $page->assertSeeInOrder(['data-testid="classOptions"', 'data-testid="classSummary"', 'data-testid="cardBar"', 'data-testid="scanButton"', 'data-testid="addWalkIn"', 'id="cardRoster"'], false);
        $page->assertDontSee('data-testid="scanPanel"', false)->assertDontSee('id="cardScan"', false);
        $page->assertDontSee('data-testid="submitAttendance"', false);
    }

    public function test_the_card_loads_with_one_read_of_the_class_beside_the_frames_own(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived'), self::registrant('bob', 'Bob Brown')], [self::checkIn('amy', 'Amy Arrived')]);

        $page = $this->get(self::card())->assertOk();

        $page->assertSeeTextInOrder(['Not here yet (1)', 'Bob Brown', 'Here (1)', 'Amy Arrived']);
        $reads = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->callsBesideTheOrganization());
        $this->assertSame(['GET /api/v1/tokens/current', 'GET /api/v1/people/'.$this->personId.'/recoveryCases', 'GET /api/v1/sessions/'.A::id(self::CLASS_WORD)], array_values(array_unique($reads)), 'The class, with its roster and its parts, is the one read beside the frame\'s: who is calling, the organization and the payment banner.');
        $this->assertSame(ShowTeachingCard::INCLUDE, $this->api->callsTo('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD))[0]['query']['include'] ?? null);
    }

    public function test_the_roster_stands_in_groups_waiting_first_then_not_here_yet_then_here_each_row_with_one_button_and_more(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonight(), [
            self::registrant('zed', 'Zed Waiting', ['etag' => '"r137e9c7fcb3442fc2b003edfa9ae6292"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'photoUrl' => ContractAnswers::PHOTO_URL]),
            self::registrant('bob', 'Bob Absent', ['noShow' => true]),
            self::registrant('dan', 'Dan Unsigned', ['etag' => '"r137e9c7fcb3442fc2b003edfa9ae6292"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
            self::registrant('held', 'Held Unpaid', ['state' => 'awaitingPayment']),
        ], [
            self::checkIn('amy', 'Amy Arrived', ['late' => true]),
            self::checkIn('zed', 'Zed Waiting', ['etag' => '"rd7252b40d363aa8ec91184d36d25789b"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
        ]);

        $page = $this->get(self::card())->assertOk();
        $html = (string) $page->getContent();

        $page->assertSeeTextInOrder(['1', 'of 4 here', '1 waiting for a signature', 'Waiting for a signature (1)', 'Zed Waiting', 'Not here yet (1)', 'Dan Unsigned', 'Not signed yet', 'Here (1)', 'Amy Arrived', 'Late', 'Did not come (1)', 'Bob Absent', 'No-show']);
        $page->assertDontSeeText('Held Unpaid')->assertDontSeeText('Not checked in');
        $this->assertSame(1, substr_count(self::groupOf($html, 'notHereYet'), '>Check in<span'), 'A person not here yet has Check in.');
        $this->assertSame(1, substr_count(self::groupOf($html, 'didNotCome'), '>Check in<span'), 'A no-show has Check in too, since they may arrive after all.');
        $this->assertStringNotContainsString('<form', self::groupOf($html, 'here'), 'A person here has no button but More where the class grants nothing.');
        $this->assertStringContainsString('data-testid="rosterRowTime"', self::groupOf($html, 'here'));
        $this->assertStringNotContainsString('<form', self::groupOf($html, 'waiting'), 'A person waiting has Show code alone, a link.');
        $this->assertSame(1, substr_count(self::groupOf($html, 'waiting'), '>Show code<span'));
        foreach (['zed', 'amy', 'bob', 'dan'] as $word) {
            $page->assertSee('href="'.self::person($word).'" data-mh-modal data-mh-tour-target="rowMore" data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="rosterRowMore"', false);
        }
        $page->assertSee('src="/photos/people/Ph0to001/photo?v=0123456789abcdef"', false);
    }

    public function test_a_tap_on_a_roster_photo_opens_it_large_titled_with_the_name_and_a_person_without_a_photo_has_no_such_page(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonight(), [
            self::registrant('amy', 'Amy Arrived', ['photoUrl' => ContractAnswers::PHOTO_URL]),
            self::registrant('bob', 'Bob Brown'),
        ]);

        $card = $this->get(self::card())->assertOk();
        $card->assertSee('href="'.self::person('amy').'/photo" data-mh-modal data-mh-page aria-label="Photo of Amy Arrived"', false)->assertDontSee(self::person('bob').'/photo', false);

        $photo = $this->get(self::person('amy').'/photo')->assertOk();
        self::assertPortalPage($photo);
        $photo->assertSee('data-mh-modal-body', false)->assertSeeTextInOrder(['Amy Arrived', 'Close']);
        $photo->assertSee('<img class="mh-roster-photo" src="/photos/people/Ph0to001/photo?v=0123456789abcdef" alt="Photo of Amy Arrived"', false)->assertSee('href="'.self::card().'" data-mh-modal-close', false);

        $this->get(self::person('bob').'/photo')->assertNotFound();
        $this->get(self::person('noSuchPerson').'/photo')->assertNotFound();
    }

    public function test_a_check_in_on_the_name_says_so_and_a_person_with_something_to_sign_moves_to_wait_with_words_to_tell_them(): void
    {
        $this->signInTeaching();
        $waiting = self::checkIn('zed', 'Zed Waiting', ['checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]);
        // Each route gives its answers in order and then keeps giving the last.
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkIns', 201, self::checkIn('amy', 'Amy Arrived'));
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkIns', 201, $waiting);
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended'])], [self::checkIn('amy', 'Amy Arrived')]);
        $this->scriptRoster($this->tonight(), [self::registrant('zed', 'Zed Waiting', ['etag' => '"r137e9c7fcb3442fc2b003edfa9ae6292"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]])], [$waiting]);
        // Once they sign on their phone, the server checks them in, and the next read of the card has them here.
        $this->scriptRoster($this->tonight(), [self::registrant('zed', 'Zed Waiting', ['attendance' => 'attended'])], [self::checkIn('zed', 'Zed Waiting')]);

        $this->from(self::card())->post(self::person('amy').'/check-in', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::card());
        $this->get(self::card())->assertOk()->assertDontSee('data-testid="done"', false)->assertSeeTextInOrder(['1', 'of 1 here', 'Here (1)', 'Amy Arrived']);

        $this->from(self::card())->post(self::person('zed').'/check-in', ['idempotencyKey' => str_repeat('b', 32)])->assertRedirect(self::card());
        $this->get(self::card())->assertOk()
            ->assertSeeTextInOrder(['1 waiting for a signature', 'Waiting for a signature (1)', 'Zed Waiting', 'Waiting for a signature: Liability agreement', 'Ask them to sign it on their phone.'])
            ->assertDontSee('data-testid="notHereYetGroup"', false);

        $this->get(self::card())->assertOk()->assertSeeTextInOrder(['Here (1)', 'Zed Waiting'])->assertDontSeeText('Waiting for a signature: Liability agreement');
    }

    public function test_more_opens_the_persons_sheet_with_the_rare_acts_for_their_state_each_sent_to_the_rows_own_routes(): void
    {
        $this->signInTeaching();
        $script = function (): void {
            $this->scriptRoster($this->tonightWithGuests(), [
                self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'guestCount' => 3]),
                self::registrant('bob', 'Bob Absent', ['noShow' => true]),
                self::registrant('cat', 'Cat Coming'),
                self::registrant('zed', 'Zed Waiting', ['etag' => '"r137e9c7fcb3442fc2b003edfa9ae6292"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
            ], [
                self::checkIn('amy', 'Amy Arrived', ['guestCount' => 3, 'guestsPresent' => 3, 'late' => false]),
                self::checkIn('zed', 'Zed Waiting', ['etag' => '"rd7252b40d363aa8ec91184d36d25789b"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
            ]);
        };

        $script();
        $here = $this->get(self::person('amy'))->assertOk();
        $here->assertSee('data-mh-modal-body', false)->assertSeeTextInOrder(['Amy Arrived', 'Checked in 11:02.', 'Guests here: 3 of 3', 'Fewer', 'Late', 'Left early', 'Undo check-in', 'Close']);
        $here->assertSee('action="'.self::person('amy').'/check-ins/'.A::id('amyC').'"', false)->assertSee('name="guestsPresent" value="2"', false)->assertSee('name="late" value="1"', false)
            ->assertDontSee('data-testid="rosterSheetGuestsMore"', false)->assertDontSeeText('No-show');
        $here->assertSee('href="'.self::card().'" data-mh-modal-close', false);

        $script();
        $this->get(self::person('bob'))->assertOk()->assertSeeTextInOrder(['Bob Absent', 'No-show.', 'Undo no-show'])->assertSee('action="'.self::person('bob').'/no-show"', false)->assertSee('value="DELETE"', false)
            ->assertSee('name="etag" value="&quot;rdc1f32cd6d1472a07098cdf4418e810c&quot;"', false);
        $script();
        $this->get(self::person('cat'))->assertOk()->assertSeeTextInOrder(['Cat Coming', 'Not here yet.', 'No-show'])->assertSee('value="PUT"', false)->assertDontSeeText('Undo');
        $script();
        $this->get(self::person('zed'))->assertOk()->assertSeeTextInOrder(['Zed Waiting', 'Waiting for a signature: Liability agreement.', 'Undo'])->assertSee('action="'.self::person('zed').'/check-ins/'.A::id('zedC').'"', false)->assertDontSeeText('Late');
        $script();
        $this->get(self::person('noSuchPerson'))->assertNotFound();
    }

    public function test_late_closes_the_sheet_saying_so_fewer_guests_comes_back_to_the_sheet_and_a_refusal_on_the_sheet_comes_back_to_it(): void
    {
        $this->signInTeaching();
        $checkIn = self::checkIn('amy', 'Amy Arrived', ['guestCount' => 3, 'guestsPresent' => 3]);
        $this->api->respond('PATCH', '/api/v1/checkIns/'.A::id('amyC'), 200, $checkIn);
        $this->api->respond('PATCH', '/api/v1/checkIns/'.A::id('amyC'), 200, $checkIn);

        $this->from(self::person('amy'))->patch(self::person('amy').'/check-ins/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'late' => '1', 'fromSheet' => '1'])->assertRedirect(self::card())
            ->assertSessionMissing(AdminFeedback::DONE);
        $this->from(self::person('amy'))->patch(self::person('amy').'/check-ins/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'guestsPresent' => '2', 'fromSheet' => '1'])->assertRedirect(self::person('amy'))
            ->assertSessionMissing(AdminFeedback::DONE);

        $calls = $this->api->callsTo('PATCH', '/api/v1/checkIns/'.A::id('amyC'));
        $this->assertSame([['late' => true], ['guestsPresent' => 2]], array_map(static fn (array $call): mixed => $call['body'], $calls));

        $this->api->respond('PUT', '/api/v1/registrations/'.A::id('bob').'/noShow', 409, A::refusal('attendanceSubmitted', 'This class\'s attendance is already submitted.'));
        $this->put(self::person('bob').'/no-show', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'fromSheet' => '1'])->assertRedirect(self::person('bob'));
        $this->scriptRoster($this->tonight(), [self::registrant('bob', 'Bob Absent')]);
        $this->get(self::person('bob'))->assertOk()->assertSee('data-testid="rosterSheetRefused"', false)->assertSeeTextInOrder(['Bob Absent', 'This class\'s attendance is already submitted.', 'No-show']);
    }

    public function test_mark_completed_is_each_here_rows_button_once_the_class_has_started_and_the_class_grants_a_certification(): void
    {
        $this->signInTeaching();
        $granted = [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'CNC router']];
        $session = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), true, ['grantedCertifications' => $granted]);
        $people = [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']), self::registrant('cat', 'Cat Completed', ['etag' => '"r5d395e3d6f537c018c803c83bf3b98e7"', 'attendance' => 'attended', 'completedAt' => A::MOMENT, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => $granted]), self::registrant('dan', 'Dan Coming')];
        $checkIns = [self::checkIn('amy', 'Amy Arrived'), self::checkIn('cat', 'Cat Completed')];

        // Each route gives its answers in order and then keeps giving the last.
        $this->scriptRoster($session, $people, $checkIns);
        $this->scriptRoster($session, $people, $checkIns);
        $this->scriptRoster(self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), true, ['grantedCertifications' => []]), $people, $checkIns);
        $this->get(self::card())->assertOk()->assertDontSeeText('Mark completed')->assertDontSee('data-testid="submitAttendance"', false);

        $this->travelTo($this->now->setTime(18, 30));
        $html = (string) $this->get(self::card())->assertOk()->assertSeeTextInOrder(['1 completed', 'Submit attendance', 'Here (2)', 'Amy Arrived', 'Mark completed', 'Cat Completed', 'Completed'])->getContent();
        $this->assertStringContainsString('<form method="post" action="'.self::person('amy').'/completion"', $html);
        $this->assertMatchesRegularExpression('#action="'.preg_quote(self::person('cat'), '#').'/completion"[^>]*>\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="_method" value="DELETE">\s*<input type="hidden" name="etag" value="'.preg_quote(e((string) $people[1]['etag']), '#').'">\s*<button type="submit" class="btn mh-btn--soft mh-roster__done" aria-pressed="true">#', $html, 'Completed is pressed, a press undoes it, and it carries the tag of the person\'s row of the roster.');
        $this->assertStringNotContainsString('Mark completed', self::groupOf($html, 'notHereYet'));

        $this->get(self::card())->assertOk()->assertDontSeeText('Mark completed')->assertSeeText('Submit attendance');
    }

    public function test_a_class_granting_two_certifications_asks_which_were_earned_sends_the_ones_ticked_and_names_them_after(): void
    {
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $granted = [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'CNC router'], ['id' => A::id('saw'), 'etag' => '"r98f1733a8e92ec0ace5edbf87a755df0"', 'name' => 'Track saw']];
        $session = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), true, ['grantedCertifications' => $granted]);
        $amy = self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']);
        $cat = self::registrant('cat', 'Cat Completed', ['etag' => '"r5d395e3d6f537c018c803c83bf3b98e7"', 'attendance' => 'attended', 'completedAt' => A::MOMENT, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [$granted[1]]]);
        $this->scriptRoster($session, [$amy, $cat], [self::checkIn('amy', 'Amy Arrived'), self::checkIn('cat', 'Cat Completed')]);

        $roster = $this->get(self::card())->assertOk();

        $roster->assertSee('<a class="btn btn-outline-primary" href="'.self::person('amy').'/completion" data-mh-modal data-mh-target="'.ShowTeachingCard::ROSTER.'">Mark completed', false);
        $roster->assertDontSee('<form method="post" action="'.self::person('amy').'/completion"', false);
        $roster->assertSeeTextInOrder(['Cat Completed', 'Track saw', 'Completed']);

        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $session);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/registrations', 200, A::list([$amy, $cat]));
        $form = $this->get(self::person('amy').'/completion')->assertOk();

        $form->assertSee('data-mh-modal-body', false)->assertSeeTextInOrder(['Mark completed', 'Amy Arrived', 'CNC router', 'Track saw', 'Cancel', 'Mark completed']);
        $this->assertSame(2, substr_count((string) $form->getContent(), ' checked>'));

        $this->api->respond('PUT', '/api/v1/registrations/'.A::id('amy').'/completion', 200, $amy);
        $this->from(self::person('amy').'/completion')->put(self::person('amy').'/completion', ['etag' => '', 'certificationIds' => ['', A::id('saw')]])->assertRedirect(self::card());

        $this->assertSame(['mark' => 'completed', 'certificationIds' => [A::id('saw')]], $this->api->callsTo('PUT', '/api/v1/registrations/'.A::id('amy').'/completion')[0]['body']);
    }

    public function test_a_refused_mark_is_shown_in_its_row_in_the_servers_words_with_the_roster_as_it_stands(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived')]);
        $this->api->respond('PUT', '/api/v1/registrations/'.A::id('amy').'/completion', 409, A::refusal('attendanceSubmitted', 'This class\'s attendance is already submitted.'));

        $this->from(self::card())->put(self::person('amy').'/completion', ['etag' => ''])->assertRedirect(self::card());

        $this->get(self::card())->assertOk()->assertSee('data-testid="rosterRowRefused"', false)
            ->assertSeeTextInOrder(['Not here yet (1)', 'Amy Arrived', 'This class\'s attendance is already submitted.']);
    }

    public function test_submit_attendance_counts_what_it_submits_and_comes_back_to_the_card_which_says_so_with_the_roster_in_words(): void
    {
        // The class, this evening, has started, so its attendance can be submitted now.
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $people = [
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'completedAt' => A::MOMENT]),
            self::registrant('bob', 'Bob Arrived', ['attendance' => 'attended']),
            self::registrant('cat', 'Cat Absent'),
        ];
        $checkIns = [self::checkIn('amy', 'Amy Arrived'), self::checkIn('bob', 'Bob Arrived')];
        $submitted = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), false, ['attendanceSubmittedAt' => A::MOMENT]);
        // Each route gives its answers in order and then keeps giving the last: the card before, after, and once the roster is refused.
        $this->scriptRoster($this->tonight(), $people, $checkIns);
        $this->scriptRoster($submitted, $people, $checkIns);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/registrations', 403, A::refusal('permissionMissing', 'You can\'t see this roster any more.'));

        $this->get(self::card())->assertOk()
            ->assertSeeTextInOrder(['Submit attendance', 'Submit attendance?', '2 checked in, 1 completed, 1 did not come.', 'Here (2)'])
            ->assertSee('action="'.self::card().'/attendance-submission"', false);

        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/submitAttendance', 200, $this->tonight());
        $this->post(self::card().'/attendance-submission', ['etag' => '"r651ecfa386656a77dbb83b11590b8f72"', 'idempotencyKey' => str_repeat('b', 32)])->assertRedirect(self::card());
        $this->assertSame(str_repeat('b', 32), $this->api->callsTo('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/submitAttendance')[0]['headers']['Idempotency-Key'] ?? null);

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
        // The class, this evening, has started, so its attendance can be submitted now.
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/submitAttendance', 422, A::refusal('requirementsNotMet', 'Amy Arrived is marked completed and has no ID check on record.'));

        $this->from(self::card())->post(self::card().'/attendance-submission', ['etag' => '"r651ecfa386656a77dbb83b11590b8f72"', 'idempotencyKey' => str_repeat('h', 32)])->assertRedirect(self::card());

        $this->scriptGuests($this->tonightWithGuests());
        $this->get(self::card())->assertOk()->assertSee('data-testid="submitRefused"', false)
            ->assertSeeTextInOrder(['Amy Arrived is marked completed and has no ID check on record.', 'Submit attendance', 'Amy Arrived']);
    }

    public function test_the_card_shows_nothing_of_an_id_check_and_its_forms_are_gone(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonightWithGuests(), [
            self::registrant('amy', 'Amy Arrived'),
            self::registrant('bob', 'Bob Waiting'),
        ]);

        $page = $this->get(self::card())->assertOk();

        $page->assertSeeText('Amy Arrived')->assertDontSeeText('ID')->assertDontSeeText('Photo')->assertDontSee('data-mh-camera', false)->assertDontSee('/identityCheck', false)->assertDontSee('/private-photo', false);
        $this->get(self::person('amy').'/identity-check')->assertNotFound();
        $this->get(self::person('amy').'/private-photo')->assertNotFound();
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
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([$this->tonightWithGuests()]));

        $this->get('/portal/teaching')->assertOk()->assertSeeText('8 registered and 4 guests, 5 checked in and 2 guests');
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
            $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
            $this->scriptGuests($this->tonightWithGuests());
        };

        $this->assertControlsDisabledNotLeftOut(self::card(), [], $script);
        $this->assertControlsDisabledNotLeftOut(self::person('amy'), [], $script);
    }

    public function test_where_the_class_says_the_person_may_not_take_its_attendance_each_control_of_the_card_and_the_sheet_is_drawn_disabled(): void
    {
        // The class has started, so Submit attendance stands, and it grants a certification, so Amy, here, has Mark completed.
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $script = function (bool $mayTake): void {
            $session = $this->tonightWithGuests(['grantedCertifications' => [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'CNC router']]]);
            $session['yours']['mayTakeAttendance'] = $mayTake;
            $session['yours']['maySubmitAttendance'] = $mayTake;
            $this->scriptRoster($session, [
                self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'guestCount' => 3]),
                self::registrant('bob', 'Bob Coming', ['guestCount' => 1]),
                self::registrant('zed', 'Zed Waiting', ['etag' => '"r137e9c7fcb3442fc2b003edfa9ae6292"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
            ], [
                self::checkIn('amy', 'Amy Arrived', ['guestCount' => 3, 'guestsPresent' => 2]),
                self::checkIn('zed', 'Zed Waiting', ['etag' => '"rd7252b40d363aa8ec91184d36d25789b"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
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
        $card->assertSee('href="'.self::person('amy').'" data-mh-modal data-mh-tour-target="rowMore" data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="rosterRowMore"', false)
            ->assertDontSee('class="mh-roster__form"', false)->assertDontSee('/assets/portal/scan.js', false);
        $html = (string) $card->getContent();
        foreach ([['cardBar', 'scanPanelButton'], ['cardBar', 'addWalkIn'], ['cardBar', 'submitBox'], ['cardRoster', 'rosterRowCheckIn']] as [$part, $testid]) {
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
        $session = $this->tonightWithGuests();
        $session['yours']['maySubmitAttendance'] = false;
        $this->scriptRoster($session, [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended'])], [self::checkIn('amy', 'Amy Arrived')]);

        $card = $this->get(self::card())->assertOk();

        self::assertControlDisabled($card, 'submitBox');
        $this->assertDoesNotMatchRegularExpression('#<button type="button"[^>]*\sdisabled[^>]*data-testid="scanPanelButton"#', (string) $card->getContent(), 'Taking the attendance is still offered.');
    }

    public function test_a_check_in_in_place_redraws_the_roster_with_its_summary_and_says_so_with_the_name(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkIns', 201, self::checkIn('amy', 'Amy Arrived'));
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']), self::registrant('bob', 'Bob Coming')], [self::checkIn('amy', 'Amy Arrived')]);

        $this->call('POST', self::person('amy').'/check-in', ['idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowTeachingCard::ROSTER, self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::ROSTER))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowTeachingCard::ROSTER);
        $this->assertMatchesRegularExpression('#Not here yet \(1\).*id="rosterRow-'.A::id('bob').'".*Here \(1\).*id="rosterRow-'.A::id('amy').'"#s', $parts['cardRoster'], 'The row stands under Here, by its id.');
        $this->assertMatchesRegularExpression('#<span class="mh-teach__count">1</span> of 2 here#', $parts['cardFacts']);
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertStringContainsString('data-mh-target="'.ShowTeachingCard::ROSTER.'"', $parts['cardRoster'], 'Bob\'s Check in names the same parts.');
    }

    public function test_a_refused_mark_in_place_is_drawn_in_its_row_inside_the_roster(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkIns', 409, A::refusal('attendanceSubmitted', 'This class\'s attendance is already submitted.'));
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived'), self::registrant('bob', 'Bob Coming')]);

        $this->call('POST', self::person('amy').'/check-in', ['idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowTeachingCard::ROSTER, self::card()))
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
        $late = self::checkIn('amy', 'Amy Arrived', ['late' => true]);
        $this->api->respond('PATCH', '/api/v1/checkIns/'.A::id('amyC'), 200, $late);
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended'])], [$late]);

        $this->call('PATCH', self::person('amy').'/check-ins/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'late' => '1', 'fromSheet' => '1'], [], [], InPlace::fromModal(self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::ROSTER))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="rosterRow-'.A::id('amy').'".*?<span class="mh-roster__mark">Late</span>#s', InPlace::part($html, 'cardRoster'));
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_the_guests_steps_keep_the_sheet_open_and_redraw_its_count(): void
    {
        $this->signInTeaching();
        $two = self::checkIn('amy', 'Amy Arrived', ['guestCount' => 3, 'guestsPresent' => 2]);
        $this->api->respond('PATCH', '/api/v1/checkIns/'.A::id('amyC'), 200, $two);
        $this->scriptRoster($this->tonight(), [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'guestCount' => 3])], [$two]);

        $this->call('PATCH', self::person('amy').'/check-ins/'.A::id('amyC'), ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'guestsPresent' => '2', 'fromSheet' => '1'], [], [], InPlace::fromModal(self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::person('amy'));
        $sheet = (string) $this->get(self::person('amy'), ['MH-Modal' => '1'])->assertOk()->getContent();

        $this->assertStringContainsString('<span>Guests here: 2 of 3</span>', $sheet);
        $this->assertSame(2, substr_count($sheet, 'data-mh-step>'), 'Fewer and More are steps.');
        $this->assertStringNotContainsString('data-testid="done"', $sheet);
    }

    public function test_mark_completed_in_place_redraws_the_row_and_says_so(): void
    {
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $granted = [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'CNC router']];
        $session = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), true, ['grantedCertifications' => $granted]);
        $done = self::registrant('amy', 'Amy Arrived', ['etag' => '"r5d395e3d6f537c018c803c83bf3b98e7"', 'attendance' => 'attended', 'completedAt' => A::MOMENT, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => $granted]);
        $this->api->respond('PUT', '/api/v1/registrations/'.A::id('amy').'/completion', 200, $done);
        $this->scriptRoster($session, [$done], [self::checkIn('amy', 'Amy Arrived')]);

        $this->call('PUT', self::person('amy').'/completion', ['etag' => ''], [], [], InPlace::pressed(ShowTeachingCard::ROSTER, self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::ROSTER))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="rosterRow-'.A::id('amy').'".*?aria-pressed="true">.*?Completed#s', InPlace::part($html, 'cardRoster'));
        $this->assertStringContainsString('1 completed', InPlace::part($html, 'cardFacts'));
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_submit_attendance_in_place_redraws_the_whole_card_as_submitted_and_says_so(): void
    {
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $people = [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']), self::registrant('cat', 'Cat Absent')];
        $submitted = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), true, ['attendanceSubmittedAt' => A::MOMENT]);
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/submitAttendance', 200, $submitted);
        $this->scriptRoster($submitted, $people, [self::checkIn('amy', 'Amy Arrived')]);

        $this->call('POST', self::card().'/attendance-submission', ['etag' => '"r651ecfa386656a77dbb83b11590b8f72"', 'idempotencyKey' => str_repeat('b', 32)], [], [], InPlace::pressed(ShowTeachingCard::WHOLE, self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::WHOLE))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowTeachingCard::WHOLE);
        $this->assertStringContainsString('Attendance submitted', $parts['cardFacts']);
        $this->assertStringContainsString('Did not come (1)', $parts['cardRoster']);
        foreach (['cardCodes', 'cardBar'] as $emptied) {
            $this->assertStringNotContainsString('<button', $parts[$emptied], $emptied.' offers nothing more.');
        }
        $this->assertStringContainsString('data-mh-notice data-testid="done">Attendance submitted</div>', $html);
    }

    public function test_edit_the_program_opens_its_page_for_a_listed_instructor_and_is_drawn_disabled_for_one_not_on_the_list(): void
    {
        $this->signInTeaching();
        $session = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0));
        $this->scriptRoster($session, []);
        $this->api->respond('GET', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program', ['yours' => ProgramAnswers::yoursAsInstructor()]));

        $listed = (string) $this->get('/portal/teaching/'.A::id(self::CLASS_WORD).'/options')->assertOk()->getContent();
        $this->drawAfresh();
        $this->signInTeaching();
        $this->scriptRoster($session, []);
        $notListed = $this->get('/portal/teaching/'.A::id(self::CLASS_WORD).'/options')->assertOk();

        $this->assertStringContainsString('href="http://localhost/portal/teaching/programs/'.A::id('program').'/text?sessionId='.A::id(self::CLASS_WORD).'" data-mh-modal data-mh-target="'.ShowTeachingCard::FOOT.'" data-testid="editProgram">Edit the class</a>', $listed, 'Edit the class stands among the class\'s options.');
        $button = HTMLDocument::createFromString((string) $notListed->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="editProgram"]');
        $this->assertNotNull($button);
        $this->assertSame('BUTTON', $button->tagName);
        $this->assertTrue($button->hasAttribute('disabled'));
        $this->assertSame(ShowProgramText::ONLY_INSTRUCTORS, $button->getAttribute('title'));
    }

    public function test_did_not_complete_opens_its_form_from_the_sheet_and_sends_the_note(): void
    {
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $granted = [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'CNC router']];
        $session = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), true, ['grantedCertifications' => $granted]);
        $amy = self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']);
        $this->scriptRoster($session, [$amy], [self::checkIn('amy', 'Amy Arrived')]);

        $this->get(self::person('amy'))->assertOk()
            ->assertSee('href="'.self::person('amy').'/did-not-complete" data-mh-modal data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="rosterSheetNotCompleted">Did not complete</a>', false);
        $this->get(self::person('amy').'/did-not-complete')->assertOk()
            ->assertSee('data-mh-modal-body', false)->assertSeeTextInOrder(['Did not complete', 'Amy Arrived', 'Note for whoever teaches them next: why, and what is left to do', 'Cancel', 'Save']);

        $this->api->respond('PUT', '/api/v1/registrations/'.A::id('amy').'/completion', 200, ['etag' => '"r5f90c9eaabb53a01b0082e82f7993458"', ...$amy, 'notCompletedAt' => A::MOMENT, 'completionNote' => 'Needs the router part again.']);
        $this->from(self::person('amy').'/did-not-complete')->put(self::person('amy').'/did-not-complete', ['etag' => '"rdc1f32cd6d1472a07098cdf4418e810c"', 'note' => 'Needs the router part again.'])
            ->assertRedirect(self::card())->assertSessionMissing(AdminFeedback::DONE);

        $this->assertSame(['mark' => 'incomplete', 'note' => 'Needs the router part again.'], $this->api->callsTo('PUT', '/api/v1/registrations/'.A::id('amy').'/completion')[0]['body']);
    }

    public function test_a_person_marked_did_not_complete_reads_so_on_the_row_with_the_note_and_undo_on_the_sheet_and_an_earlier_note_shows_on_a_later_class(): void
    {
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $granted = [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'CNC router']];
        $session = self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), true, ['grantedCertifications' => $granted]);
        $earlier = ['session' => ['id' => A::id('earlierClass'), 'etag' => '"r2ae9fdeec76eaae25a88f428cc7e582b"', 'name' => 'Woodshop basics'], 'endsAt' => $this->now->subDays(14)->setTime(21, 0)->format(C::MOMENT), 'note' => 'Left before the router practice.'];
        $people = [
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'notCompletedAt' => $this->now->setTime(18, 20)->format(C::MOMENT), 'completionNote' => 'Needs the router part again.']),
            self::registrant('bob', 'Bob Back', ['attendance' => 'attended', 'notCompletedBefore' => $earlier]),
        ];
        $checkIns = [self::checkIn('amy', 'Amy Arrived'), self::checkIn('bob', 'Bob Back')];

        $this->scriptRoster($session, $people, $checkIns);
        $this->get(self::card())->assertOk()->assertSeeTextInOrder(['Amy Arrived', 'Did not complete', 'Mark completed', 'Bob Back', 'Did not complete before', 'Mark completed']);

        $this->scriptRoster($session, $people, $checkIns);
        $amy = $this->get(self::person('amy'))->assertOk()->assertSeeTextInOrder(['Amy Arrived', 'Did not complete '.$this->now->format('D j M').': Needs the router part again.', 'Undo Did not complete']);
        $amy->assertSee('name="undoing" value="notCompleted"', false)->assertDontSee('data-testid="rosterSheetNotCompleted"', false);
        $this->scriptRoster($session, $people, $checkIns);
        $this->get(self::person('bob'))->assertOk()->assertSeeText('Did not complete Woodshop basics, '.$this->now->subDays(14)->format('D j M Y').': Left before the router practice.');

        $this->api->respond('DELETE', '/api/v1/registrations/'.A::id('amy').'/completion', 200, ['etag' => '"rca63e16d80e69da21164d86e1fc4eb35"', ...$people[0], 'notCompletedAt' => null, 'completionNote' => null]);
        $this->from(self::person('amy'))->delete(self::person('amy').'/completion', ['etag' => '"rdc1f32cd6d1472a07098cdf4418e810c"', 'undoing' => 'notCompleted', 'fromSheet' => '1'])
            ->assertRedirect(self::card())->assertSessionMissing(AdminFeedback::DONE);
    }

    public function test_the_card_reads_its_stage_and_orders_its_groups_chooses_each_rows_button_and_the_bars_primary_by_it(): void
    {
        $granted = [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'CNC router']];
        $people = [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']), self::registrant('dan', 'Dan Coming')];
        $here = [self::checkIn('amy', 'Amy Arrived')];
        $session = fn (array $fields = []): array => self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), true, ['grantedCertifications' => $granted, 'checkInOpensAt' => $this->now->setTime(17, 0)->format(C::MOMENT), ...$fields]);
        $before = $this->cardAt('12:00', $session(), $people);
        $this->assertStringContainsString('data-mh-stage="before">Starts in 6 hours</span>', $before);
        $this->assertStringContainsString('2</span> registered', InPlace::part($before, 'cardFacts'));
        $this->assertStringContainsString('Registered (2)', $before);
        $this->assertStringNotContainsString('rosterRowCheckIn', $before, 'Before check-in opens a row has More alone.');
        $this->assertStringNotContainsString('startTimeEntry', InPlace::part($before, 'cardBar'));
        $this->assertStringNotContainsString('submitAttendance', InPlace::part($before, 'cardBar'), 'Before the class starts the bar holds Scan and Walk-in alone.');

        $door = $this->cardAt('17:30', $session(), $people, $here);
        $this->assertStringContainsString('data-mh-stage="door">Check-in open · starts in 30 min</span>', $door);
        $this->assertMatchesRegularExpression('#Not here yet \(1\).*Dan Coming.*Here \(1\).*Amy Arrived#s', InPlace::part($door, 'cardRoster'));
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary" data-mh-tour-target="checkIn">Check in', self::groupOf($door, 'notHereYet'));

        $running = $this->cardAt('18:30', $session(), $people, $here);
        $this->assertStringContainsString('data-mh-stage="running">In progress · started 6:00</span>', $running);
        $this->assertMatchesRegularExpression('#Here \(1\).*Amy Arrived.*Not here yet \(1\).*Dan Coming#s', InPlace::part($running, 'cardRoster'));
        $this->assertStringContainsString('data-testid="submitAttendance"', InPlace::part($running, 'cardBar'), 'A class with no Start class submits its attendance once it runs.');
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary" data-mh-tour-target="markCompleted">Mark completed', self::groupOf($running, 'here'));

        $ended = $this->cardAt('20:30', $session(), $people, $here);
        $this->assertStringContainsString('data-mh-stage="ended">Ended 8:00 · attendance due</span>', $ended);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary" data-mh-tour-target="markCompleted">Mark completed', self::groupOf($ended, 'here'), 'After the end, completion is the work.');
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary" data-mh-tour-target="checkIn">Check in', self::groupOf($ended, 'notHereYet'), 'And arriving the exception.');
        $this->assertStringContainsString('data-testid="submitAttendance"', InPlace::part($ended, 'cardBar'));

        $submitted = $this->cardAt('21:00', $session(['attendanceSubmittedAt' => A::MOMENT]), $people, $here);
        $this->assertStringContainsString('data-mh-stage="submitted">Attendance submitted</span>', $submitted);
        $this->assertStringNotContainsString('data-testid="cardBar"', $submitted, 'Once submitted the bar is not drawn.');
        $this->assertMatchesRegularExpression('#Here \(1\).*Did not come \(1\)#s', InPlace::part($submitted, 'cardRoster'));
    }

    public function test_the_summary_counts_the_messages_and_the_unread_and_opens_the_classs_threads_unread_first(): void
    {
        $this->signInTeaching();
        $people = [
            self::registrant('amy', 'Amy Arrived', ['etag' => '"r37e3895bbb228df3f75d5f47546303e6"', 'messageCount' => 2, 'unreadMessageCount' => 0, 'lastMessageAt' => $this->now->setTime(11, 0)->format(C::MOMENT), 'lastMessageWrittenAs' => 'instructor', 'lastMessageExcerpt' => 'Yes, bring it.']),
            self::registrant('bob', 'Bob Brown', ['etag' => '"r34c5c8f3e4ca737f23dfba7f1fb3bfda"', 'messageCount' => 1, 'unreadMessageCount' => 1, 'lastMessageAt' => $this->now->modify('-1 day')->format(C::MOMENT), 'lastMessageWrittenAs' => 'student', 'lastMessageExcerpt' => 'Is there parking?']),
            self::registrant('cat', 'Cat Quiet'),
        ];
        $this->scriptRoster($this->tonight(), $people);

        $html = (string) $this->get(self::card())->assertOk()->getContent();

        $this->assertStringContainsString('href="'.self::card().'/messages" data-mh-modal data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="summaryMessages"><span class="mh-unread-dot" data-testid="summaryMessagesUnread"></span>3 messages, 1 unread</a>', $html);
        $this->assertStringContainsString('data-testid="summaryMessages"', InPlace::part($html, 'cardFacts'), 'The line stands in the summary, which a press redraws.');
        $this->assertStringContainsString('aria-label="1 message with Bob Brown" data-mh-unread="true"', $html, 'Bob\'s badge is filled.');
        $this->assertStringContainsString('aria-label="2 messages with Amy Arrived" data-mh-target', $html, 'Amy\'s is plain.');

        $this->scriptRoster($this->tonight(), $people);
        $threads = $this->get(self::card().'/messages')->assertOk();
        $threads->assertSee('data-mh-modal-stays', false)->assertSeeTextInOrder(['Messages', 'Woodshop basics', '3 messages, 1 unread', 'Bob Brown', 'Is there parking?', 'Yesterday', 'Amy Arrived', 'You: Yes, bring it.', '11:00 am']);
        $threads->assertDontSeeText('Cat Quiet');
        $this->assertSame(1, substr_count((string) $threads->getContent(), 'data-testid="threadUnread"'), 'Only Bob\'s thread carries the dot.');
        $threads->assertSee('href="'.self::card().'/registrations/'.A::id('bob').'/messages" data-mh-modal', false);
    }

    public function test_class_options_hold_the_classs_acts_in_sections_and_draw_one_the_person_may_not_use_disabled(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tonight(), []);

        $card = (string) $this->get(self::card())->assertOk()->getContent();
        $this->assertStringContainsString('href="'.self::card().'/options" data-mh-modal data-mh-tour-target="askForChange" data-mh-target="'.ShowTeachingCard::FOOT.'" data-testid="classOptions">'.ShowTeachingCard::CLASS_OPTIONS.'<', $card, 'Class options reads in words at every width.');
        $this->assertStringContainsString('data-testid="classOptions"', InPlace::part($card, 'cardHead'), 'Class options stands in the head.');
        $this->assertStringNotContainsString('data-testid="messageClass"', $card, 'The card\'s acts on the class stand in its options.');

        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkInTablets', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('GET', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program', ['yours' => ProgramAnswers::yoursAsInstructor()]));
        $options = $this->get(self::card().'/options')->assertOk();
        $options->assertSee('data-mh-modal-stays', false)
            ->assertSeeTextInOrder([ShowTeachingCard::CLASS_OPTIONS, 'Woodshop basics', 'People', 'Message the class', 'This session', 'Note', 'Links', 'Ask to move', 'Ask to cancel', 'Check-in tablets', 'The class', 'Edit the class', 'Money', 'Ask for a reimbursement', 'Close']);
        self::assertControlDisabled($options, 'messageClass');
    }

    public function test_the_persons_sheet_stands_in_sections_each_drawn_only_where_it_has_an_act(): void
    {
        $this->travelTo($this->now->setTime(18, 30));
        $this->signInTeaching();
        $granted = [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'CNC router']];
        $script = function () use ($granted): void {
            $this->scriptRoster(self::taught(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), true, ['grantedCertifications' => $granted]), [
                self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'guestCount' => 2, 'messageCount' => 2]),
                self::registrant('dan', 'Dan Coming'),
            ], [self::checkIn('amy', 'Amy Arrived', ['guestCount' => 2, 'guestsPresent' => 1])]);
        };

        $script();
        $here = $this->get(self::person('amy'))->assertOk();
        $here->assertSeeTextInOrder(['Amy Arrived', 'Guests', 'Guests here: 1 of 2', 'Attendance', 'Late', 'Left early', 'Undo check-in', 'Completion', 'Mark completed', 'Did not complete', 'Registration', 'Messages (2)', 'Close']);
        $here->assertDontSee('data-testid="rosterSheetSectionSign"', false);

        $script();
        $coming = $this->get(self::person('dan'))->assertOk();
        $coming->assertSeeTextInOrder(['Dan Coming', 'Attendance', 'Check in', 'No-show', 'Registration', 'Messages']);
        $coming->assertSee('action="'.self::person('dan').'/check-in"', false)->assertDontSeeText('Guests here')->assertDontSeeText('Completion');
    }

    /**
     * The card as it is read at a time of today, signed in afresh, with the class, its registrations and its
     * check-ins scripted.
     *
     * @param  string  $at  The time, as "17:30".
     * @param  array<string, mixed>  $session  The class.
     * @param  list<array<string, mixed>>  $people  Its registrations.
     * @param  list<array<string, mixed>>  $checkIns  Its check-ins.
     */
    private function cardAt(string $at, array $session, array $people, array $checkIns = []): string
    {
        [$hour, $minute] = array_map(intval(...), explode(':', $at));
        $this->travelTo($this->now->setTime($hour, $minute));
        $this->drawAfresh();
        $this->signInTeaching();
        $this->scriptRoster($session, $people, $checkIns);

        return (string) $this->get(self::card())->assertOk()->getContent();
    }
}
