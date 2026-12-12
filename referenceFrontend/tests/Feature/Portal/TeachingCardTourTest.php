<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\SignIn\SessionSignInStore;
use App\Services\Theme\ThemeChoice;
use App\Support\FrontendWiring;
use App\Support\Portal\TeachingCardTour;
use App\Support\SignIn\TokenGrant;
use App\Support\Tours\TourStep;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\PricingLevelAnswers;

/**
 * The guided tour of the instructor's card (docs/design.md POR-21, POR-12, EVT-48), with the client faked: its
 * fourteen steps in the card's order; Take the tour, which asks the server to set the practice class for the
 * tour, scans once so the card shows the answer with Add a walk-in, and starts the tour on the card it comes back
 * to; Start over; the practice class's card, which the server answers as any class, with its banner and the "?"
 * button that starts the tour, the tour drawn to start by itself, and the mark that keeps it done once its
 * attendance is submitted; a real class's card, which draws the notice that offers the tour on the practice
 * class the server lists and the small link kept after it, and nothing else of the tour; and every part of it
 * drawn hidden, so with script off nothing of it shows. Each part carries the version the person took, from one
 * read of the frontend's app data for them a page, or unknown where the read is refused, the member system is
 * away or its answer cannot be read; a page with no tour, after the first page of a sign-in, which reads the
 * person's theme (App\Services\Theme\ThemeChoice), reads none.
 */
final class TeachingCardTourTest extends PortalTestCase
{
    /** The practice class's card. */
    private const string PRACTICE = 'http://localhost/portal/teaching/'.C::PRACTICE;

    /** The address that sets the practice class for the tour. */
    private const string TOUR = self::PRACTICE.'/tour';

    /** The practice class's path in the API. */
    private const string PRACTICE_API = '/api/v1/events/'.C::PRACTICE;

    /** The real class the tests open. */
    private const string CLASS_WORD = 'woodClass';

    /** Now: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([A::id(self::CLASS_WORD), C::PRACTICE] as $class) {
            $this->api->fallback('GET', '/api/v1/events/'.$class.'/checkInTablets', 200, ['items' => []]);
        }
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/courses/'.A::id('course'), 404, A::refusal('notFound', 'This was not found.'));
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/eventWaitlistEntries', 200, A::list([]));
    }

    public function test_the_tour_is_declared_with_its_name_its_version_and_fourteen_steps_in_the_cards_order(): void
    {
        $tour = TeachingCardTour::tour();

        $this->assertSame(['teachingCard', 1], [$tour->name, $tour->version]);
        $this->assertSame([
            [null, 'This is a practice class. Nothing you press here is saved, charged or sent.'],
            ['classSummary', 'How many people are here, the guests with them, and anyone still waiting to sign.'],
            ['startClass', 'Only on a class paid by the hours taught. Press it when you start.'],
            ['scanPanel', "Scan each person's badge or pass as they arrive. The answer shows here."],
            ['addWalkIn', 'A walk-in is a person at the door who is not on the roster. You can let them in even if the class is full or has started.'],
            ['walkInCode', 'They scan this code with their own phone, then register and pay there. You take no money. One code is for one person and the people they register with them, and lasts ten minutes.'],
            ['checkIn', 'Or press Check in beside a name.'],
            ['waitingGroup', 'A person who has something left to sign waits here after you check them in. Show them a code to sign on their phone, or email them the link.'],
            ['signingCode', 'They scan this code with their own phone and sign there. Or send the link to their email from the three dots.'],
            ['rowMore', 'Late, Left early, No-show, the guests who came, and Undo for each.'],
            ['hereGroup', 'Everyone who is checked in.'],
            ['markCompleted', 'Once the last meeting has started, mark each person who passed. They get the certification when you submit attendance.'],
            ['submitAttendance', "Press this when the class is over. You can't submit while a walk-in is still paying."],
            ['askForChange', 'Once somebody is signed up, an admin approves a move or a cancel. Before that, you do it yourself.'],
        ], array_map(static fn (TourStep $step): array => [$step->target, $step->text], $tour->steps));
    }

    public function test_take_the_tour_sets_the_practice_class_for_the_tour_scans_once_and_the_card_starts_the_tour_once(): void
    {
        $this->signInTeaching();
        $this->scriptPractice();
        $this->api->respond('POST', self::PRACTICE_API.'/reset', 200, $this->practiceEvent());
        $this->api->respond('POST', self::PRACTICE_API.'/checkIns', 422, A::refusal('notRegistered', 'This person is not registered for this class. A seat is free: they can register on their own phone.'));
        $made = $this->now->format(C::MOMENT);
        $this->api->respond('POST', self::PRACTICE_API.'/walkInCodes', 201, ['id' => 'practiceWalkInCode0001', 'etag' => '"r8156662291f5b484d0e1ce55f285ffee"', 'eventId' => C::PRACTICE, 'createdAt' => $made, 'expiresAt' => $this->now->modify('+10 minutes')->format(C::MOMENT), 'status' => 'open', 'secret' => 'practice-walkIn-1']);

        $this->get(self::TOUR)->assertStatus(303)->assertRedirect(self::PRACTICE);
        $page = $this->get(self::PRACTICE)->assertOk();
        $html = (string) $page->getContent();

        $this->assertSame([['forTour' => true]], array_column($this->api->callsTo('POST', self::PRACTICE_API.'/reset'), 'body'));
        $this->assertCount(1, $this->api->callsTo('POST', self::PRACTICE_API.'/walkInCodes'), 'The tour adds a walk-in, whose code the card draws.');
        $this->assertSame([['meetingId' => C::PRACTICE_MEETING, 'credential' => 'practice']], array_map(static fn (array $call): mixed => is_array($call['body']) ? array_intersect_key($call['body'], ['meetingId' => true, 'credential' => true]) : null, $this->api->callsTo('POST', self::PRACTICE_API.'/checkIns')));
        $this->assertStringContainsString('<ol class="mh-tour" hidden data-mh-tour="teachingCard" data-mh-tour-version="1" data-mh-tour-auto data-mh-tour-prepare="'.self::TOUR.'" data-mh-tour-now data-mh-tour-taken="unknown" data-testid="tour">', $html);
        $this->assertSame(14, substr_count($html, '<li data-mh-tour-step'));
        $page->assertSeeTextInOrder(['This person is not registered for this class.', 'Add a walk-in']);
        $this->assertSame(1, substr_count($html, 'src="/assets/vendor/driver.js/driver.js.iife.js?v='));
        $this->assertSame(1, substr_count($html, 'src="/assets/tour.js?v='));

        $again = (string) $this->get(self::PRACTICE)->assertOk()->getContent();
        $this->assertStringNotContainsString('data-mh-tour-now', $again, 'The tour starts at once on the card that comes back alone.');
        $this->assertStringContainsString('data-mh-tour-auto data-mh-tour-prepare="'.self::TOUR.'" data-mh-tour-taken="unknown" data-testid="tour"', $again);
    }

    public function test_the_practice_banner_has_the_question_mark_before_start_over_which_starts_the_class_over(): void
    {
        $this->signInTeaching();
        $this->scriptPractice();

        $html = (string) $this->get(self::PRACTICE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="practiceBanner">.*?<button type="button" class="btn btn-icon mh-btn--soft mh-tour-help btn-sm" data-mh-tour-start hidden aria-label="Take the tour" title="Take the tour" data-testid="tourStart">\?</button>\s*<form method="post" action="'.preg_quote(self::PRACTICE.'/reset', '#').'" data-testid="practiceStartOver" data-mh-page>#s', $html);
        $this->assertStringNotContainsString('data-mh-tour-now', $html, 'Opened plainly, the card starts the tour by itself only the first time, by way of Take the tour.');
        $this->assertStringNotContainsString('data-testid="tourOffer"', $html);
        $this->assertStringNotContainsString('data-testid="tourAgain"', $html);
        $this->assertStringNotContainsString('data-mh-practice-done', $html);

        $this->api->respond('POST', self::PRACTICE_API.'/reset', 200, $this->practiceEvent());
        $this->post(self::PRACTICE.'/reset')->assertRedirect(self::PRACTICE);
        $this->assertSame([[]], array_column($this->api->callsTo('POST', self::PRACTICE_API.'/reset'), 'body'));
    }

    public function test_the_practice_class_drawn_submitted_carries_the_mark_that_keeps_it_done(): void
    {
        $this->signInTeaching();
        $this->scriptPractice(['attendanceSubmittedAt' => $this->now->format(C::MOMENT)]);

        $html = (string) $this->get(self::PRACTICE)->assertOk()->getContent();

        $this->assertStringContainsString('<span hidden data-testid="practiceDone" data-mh-practice-done></span>', $html);
        $this->assertMatchesRegularExpression('#<script src="/assets/portal/practice\.js\?v=\d+" defer></script>#', $html);
    }

    public function test_a_real_class_draws_the_offer_and_the_link_kept_after_it_and_nothing_else_of_the_tour(): void
    {
        $this->signInTeaching();
        $this->scriptClass();

        $html = (string) $this->get($this->card())->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<div class="alert alert-info mh-tour-offer mb-3" role="status" hidden data-mh-tour-offer="teachingCard" data-mh-tour-version="1" data-mh-tour-taken="unknown" data-testid="tourOffer">\s*<p class="mh-tour-offer__line">First time here\? Take the tour on a practice class\.</p>\s*<div class="mh-tour-offer__actions">\s*<a class="btn btn-primary" href="'.preg_quote(self::TOUR, '#').'" data-testid="tourOfferTake">Take the tour</a>\s*<button type="button" class="btn mh-btn--soft" data-mh-tour-dismiss data-testid="tourOfferDismiss">Not now</button>#', $html);
        $this->assertLessThan(strpos($html, 'class="mh-page-header"'), strpos($html, 'data-testid="tourOffer"'), 'The offer is at the top.');
        $this->assertMatchesRegularExpression('#<div class="mh-page-header__actions"><a class="btn mh-btn--soft btn-sm btn-icon mh-tour-help" href="'.preg_quote(self::TOUR, '#').'" hidden aria-label="Take the tour" title="Take the tour" data-mh-tour-again="teachingCard" data-mh-tour-version="1" data-mh-tour-taken="unknown" data-testid="tourAgain">\?</a>#', $html);
        $this->assertSame(1, substr_count($html, 'src="/assets/tour.js?v='));
        foreach (['driver.js', 'driver.css', '<ol class="mh-tour"', 'data-mh-tour-start', 'practiceBanner'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, $absent.' is not on a real class.');
        }
    }

    public function test_a_real_class_offers_no_tour_where_the_server_lists_no_practice_class(): void
    {
        $this->signInTeaching();
        $this->scriptClass(false);

        $html = (string) $this->get($this->card())->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="tourOffer"', $html);
        $this->assertStringNotContainsString('data-testid="tourAgain"', $html);
    }

    public function test_with_script_off_nothing_of_the_tour_shows(): void
    {
        $this->signInTeaching();
        $this->scriptClass();

        $real = (string) $this->get($this->card())->assertOk()->getContent();
        $this->scriptPractice();
        $practice = (string) $this->get(self::PRACTICE)->assertOk()->getContent();

        foreach (['data-testid="tourOffer"' => $real, 'data-testid="tourAgain"' => $real, 'data-testid="tourStart"' => $practice, 'data-testid="tour"' => $practice] as $part => $page) {
            $this->assertMatchesRegularExpression('#<[a-z]+ [^>]*\bhidden\b[^>]*'.preg_quote($part, '#').'#', $page, $part.' is drawn hidden.');
        }
    }

    public function test_two_parts_of_a_tour_on_a_page_make_one_read_and_carry_the_version_the_person_took(): void
    {
        $this->readAppData();
        $this->signInTeaching();
        $this->scriptClass();
        $this->api->respond('GET', $this->appData(), 200, $this->appDataResponse(['tours' => (object) ['teachingCard' => 1, 'otherTour' => 4], 'practiceDone' => true]));

        $html = (string) $this->get($this->card())->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-tour-offer="teachingCard" data-mh-tour-version="1" data-mh-tour-taken="1" data-testid="tourOffer"', $html);
        $this->assertStringContainsString('data-mh-tour-again="teachingCard" data-mh-tour-version="1" data-mh-tour-taken="1" data-testid="tourAgain"', $html);
        $this->assertSame([], $this->api->callsTo('GET', $this->appData()), 'The app data comes with the read of who is calling.');
    }

    public function test_a_tour_the_person_has_not_taken_is_drawn_as_none_taken(): void
    {
        $this->readAppData();
        $this->signInTeaching();
        $this->api->respond('GET', $this->appData(), 200, $this->appDataResponse([]));
        $this->scriptPractice();

        $html = (string) $this->get(self::PRACTICE)->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-tour-taken="0" data-testid="tour"', $html);
    }

    public function test_the_tour_is_drawn_as_unknown_where_the_app_data_is_refused_or_the_member_system_is_away(): void
    {
        $this->readAppData();
        foreach ([
            'refused' => fn (): mixed => $this->api->respond('GET', $this->appData(), 403, A::refusal('permissionMissing', 'You may not read this.', permission: 'members.appData.mine.view')),
            'away' => fn (): mixed => $this->api->respond('GET', $this->appData(), 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.')),
        ] as $case => $script) {
            $this->drawAfresh();
            $this->signInTeaching();
            $script();
            $this->scriptPractice();

            $html = (string) $this->get(self::PRACTICE)->assertOk()->getContent();

            $this->assertStringContainsString('data-mh-tour-taken="unknown" data-testid="tour"', $html, $case);
        }
    }

    public function test_a_page_with_no_tour_reads_nothing_of_the_tours_taken(): void
    {
        $this->readAppData();
        $this->signInAsMember();
        $this->withSession([ThemeChoice::CHECKED => true]);

        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-mh-tour', $html);
        $this->assertSame([], $this->api->callsTo('GET', $this->appData()));
    }

    public function test_take_the_tour_and_start_over_are_not_there_for_a_class_that_is_not_the_practice_class(): void
    {
        $this->signInTeaching();

        $this->get('http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/tour')->assertClientError();
        $this->post('http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/reset')->assertClientError();
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/reset'));
    }

    /**
     * Sign a person in, whose read of who is calling says whether they teach a class that counts now.
     *
     * @param  bool  $teaching  Whether they teach.
     */
    private function signInTeaching(bool $teaching = true): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => $teaching] + A::currentToken($this->personId, $this->sessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * Script a real class this evening that the person teaches, with one person registered, and the classes on
     * today, which hold the practice class where the server lists it.
     *
     * @param  bool  $practiceListed  Whether the server lists the practice class today.
     */
    private function scriptClass(bool $practiceListed = true): void
    {
        $id = A::id(self::CLASS_WORD);
        $this->api->fallback('GET', '/api/v1/events/'.$id, 200, C::event(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), [
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false],
            'instructors' => [['id' => $this->personId, 'etag' => '"r406c2e0a0fc28d39275160d6d6675079"', 'name' => 'Sample Member', 'photoUrl' => null]],
        ]));
        $this->scriptLists($id, [[
            'id' => A::id('amy'),
            'etag' => '"r0e41a869fb43266cfd3bfd6f2c5d81de"', 'person' => ['id' => A::id('amyP'), 'etag' => '"r1066f47485bd66c0a574a4e5c1c5156e"', 'name' => 'Amy Arrived'], 'state' => 'confirmed', 'toSign' => [], 'guestCount' => 0,
            'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShowMeetingIds' => [],
        ]]);
        $this->api->fallback('GET', '/api/v1/events', 200, A::list($practiceListed ? [$this->practiceEvent()] : []));
    }

    /**
     * Script the practice class as the server answers it to its instructor, with one made-up person registered.
     *
     * @param  array<string, mixed>  $fields  Fields of the class in place of the defaults.
     */
    private function scriptPractice(array $fields = []): void
    {
        $this->api->fallback('GET', self::PRACTICE_API, 200, $this->practiceEvent($fields));
        $this->scriptLists(C::PRACTICE, [[
            'id' => 'practiceRegistration06',
            'etag' => '"r84c629241bf8a0bc6de6dde2916df22c"', 'person' => ['id' => 'practicePerson00000006', 'etag' => '"r43e9b43ef63def560862da4d839ce0ad"', 'name' => 'Sample Person'], 'state' => 'confirmed', 'toSign' => [], 'guestCount' => 0,
            'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShowMeetingIds' => [],
        ]]);
        $this->api->fallback('GET', '/api/v1/courses/'.A::id('course'), 404, A::refusal('notFound', 'This was not found.'));
    }

    /**
     * The practice class, as the server answers it.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function practiceEvent(array $fields = []): array
    {
        return C::practice($this->now->modify('-10 minutes'), [
            'instructors' => [['id' => $this->personId, 'etag' => '"r406c2e0a0fc28d39275160d6d6675079"', 'name' => 'Sample Member', 'photoUrl' => null]],
            ...$fields,
        ]);
    }

    /**
     * Script a class's roster and the lists its card reads beside it.
     *
     * @param  string  $id  The class.
     * @param  list<array<string, mixed>>  $registrants  The roster.
     */
    private function scriptLists(string $id, array $registrants): void
    {
        $this->api->fallback('GET', '/api/v1/events/'.$id.'/registrations', 200, A::list($registrants));
        $this->api->fallback('GET', '/api/v1/events/'.$id.'/checkIns', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.$id.'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.$id.'/walkInCodes', 200, A::list([]));
    }

    /**
     * The path of the frontend's app data for the signed-in person.
     */
    private function appData(): string
    {
        return '/api/v1/people/'.$this->personId.'/appData/'.$this->app->make(FrontendWiring::class)->clientId();
    }

    /**
     * The frontend's app data for the signed-in person, as readAppData answers it.
     *
     * @param  array<string, mixed>  $data  The object the frontend keeps.
     * @return array<string, mixed>
     */
    private function appDataResponse(array $data): array
    {
        $clientId = $this->app->make(FrontendWiring::class)->clientId();

        return ['etag' => '"r5d1c0a4e3b2f19087a6c5d4e3f2a1b0c"', 'personId' => $this->personId, 'client' => ['etag' => '"r0b1a2c3d4e5f60718293a4b5c6d7e8f9"', 'id' => $clientId, 'name' => 'Reference frontend'], 'data' => (object) $data];
    }

    /**
     * The real class's card at its meeting.
     */
    private function card(): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id(self::CLASS_WORD.'m0');
    }
}
