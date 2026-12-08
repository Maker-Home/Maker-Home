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
 * The guided tour of the instructor's card (docs/design.md POR-21, POR-12), with the client faked: its
 * fourteen steps in the card's order; Take the tour, which sets the practice class in the one state in
 * which every step's control is on the card and starts the tour on the card it comes back to; the
 * practice card's banner with the "?" button that starts it, and the tour drawn to start by itself; a real class's card,
 * which draws the notice that offers the tour and the small link kept after it, and nothing else of the
 * tour; and every part of it drawn hidden, so with script off nothing of it shows. Each part carries the
 * version the person took, from one read of the frontend's app data for them a page, or unknown where
 * the read is refused, the member system is away or its answer cannot be read; a page with no tour,
 * after the first page of a sign-in, which reads the person's theme (App\Services\Theme\ThemeChoice),
 * reads none.
 */
final class TeachingCardTourTest extends PortalTestCase
{
    /** The practice card's address. */
    private const string PRACTICE = 'http://localhost/portal/teaching/practice';

    /** The address that sets the practice class for the tour. */
    private const string TOUR = self::PRACTICE.'/tour';

    /** The real class the tests open. */
    private const string CLASS_WORD = 'woodClass';

    /** Now: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkInTablets', 200, ['items' => []]);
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

    public function test_take_the_tour_sets_the_practice_class_so_every_steps_control_is_on_the_card_and_the_card_starts_the_tour_once(): void
    {
        $this->signInTeaching();
        $this->post(self::PRACTICE.'/people/sample/checkIn')->assertRedirect(self::PRACTICE);

        $this->get(self::TOUR)->assertStatus(303)->assertRedirect(self::PRACTICE);
        $page = $this->get(self::PRACTICE)->assertOk();
        $html = (string) $page->getContent();

        $this->assertStringContainsString('<ol class="mh-tour" hidden data-mh-tour="teachingCard" data-mh-tour-version="1" data-mh-tour-auto data-mh-tour-prepare="'.self::TOUR.'" data-mh-tour-now data-mh-tour-taken="unknown" data-testid="tour">', $html);
        $this->assertSame(14, substr_count($html, '<li data-mh-tour-step'));
        $drawn = (string) preg_replace('#<ol class="mh-tour".*?</ol>#s', '', $html);
        foreach (TeachingCardTour::tour()->steps as $step) {
            if ($step->target !== null) {
                $this->assertStringContainsString('data-mh-tour-target="'.$step->target.'"', $drawn, $step->target.' is drawn in the tour\'s state.');
            }
        }
        $page->assertSeeTextInOrder(['This person is not registered for this class.', 'Add a walk-in', 'They scan this code with their phone.', 'Waiting to sign (1)', 'Person yet to sign', 'Not here yet (1)', 'Sample Person', 'Here (1)', 'Person with guests', 'Mark completed']);
        $this->assertStringContainsString('data-testid="startClass"', $drawn, 'Start class is not pressed.');
        $this->assertSame(1, substr_count($html, 'src="/assets/vendor/driver.js/driver.js.iife.js?v='));
        $this->assertSame(1, substr_count($html, 'src="/assets/tour.js?v='));

        $again = (string) $this->get(self::PRACTICE)->assertOk()->getContent();
        $this->assertStringNotContainsString('data-mh-tour-now', $again, 'The tour starts at once on the card that comes back alone.');
        $this->assertStringContainsString('data-mh-tour-auto data-mh-tour-prepare="'.self::TOUR.'" data-mh-tour-taken="unknown" data-testid="tour"', $again);
    }

    public function test_the_practice_banner_has_the_question_mark_before_start_over(): void
    {
        $this->signInTeaching();

        $html = (string) $this->get(self::PRACTICE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="practiceBanner">.*?<button type="button" class="btn btn-icon mh-btn--soft mh-tour-help btn-sm" data-mh-tour-start hidden aria-label="Take the tour" title="Take the tour" data-testid="tourStart">\?</button>\s*<form method="post" action="'.preg_quote(self::PRACTICE, '#').'" data-testid="practiceStartOver" data-mh-page>#s', $html);
        $this->assertStringNotContainsString('data-mh-tour-now', $html, 'Opened plainly, the card starts the tour by itself only the first time, by way of Take the tour.');
        $this->assertStringNotContainsString('data-testid="tourOffer"', $html);
        $this->assertStringNotContainsString('data-testid="tourAgain"', $html);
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

    public function test_with_script_off_nothing_of_the_tour_shows_and_the_practice_class_works_as_before(): void
    {
        $this->signInTeaching();
        $this->scriptClass();

        $real = (string) $this->get($this->card())->assertOk()->getContent();
        $this->get(self::TOUR)->assertRedirect(self::PRACTICE);
        $practice = (string) $this->get(self::PRACTICE)->assertOk()->getContent();

        foreach (['data-testid="tourOffer"' => $real, 'data-testid="tourAgain"' => $real, 'data-testid="tourStart"' => $practice, 'data-testid="tour"' => $practice] as $part => $page) {
            $this->assertMatchesRegularExpression('#<[a-z]+ [^>]*\bhidden\b[^>]*'.preg_quote($part, '#').'#', $page, $part.' is drawn hidden.');
        }
        $this->post(self::PRACTICE.'/people/sample/checkIn')->assertRedirect(self::PRACTICE);
        $this->get(self::PRACTICE)->assertOk()->assertSeeText('Sample Person is checked in.');
    }

    public function test_two_parts_of_a_tour_on_a_page_make_one_read_and_carry_the_version_the_person_took(): void
    {
        $this->readAppData();
        $this->signInTeaching();
        $this->scriptClass();
        $this->api->answer('GET', $this->appData(), 200, $this->appDataAnswer(['tours' => (object) ['teachingCard' => 1, 'otherTour' => 4], 'practiceDone' => true]));

        $html = (string) $this->get($this->card())->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-tour-offer="teachingCard" data-mh-tour-version="1" data-mh-tour-taken="1" data-testid="tourOffer"', $html);
        $this->assertStringContainsString('data-mh-tour-again="teachingCard" data-mh-tour-version="1" data-mh-tour-taken="1" data-testid="tourAgain"', $html);
        $this->assertSame([], $this->api->callsTo('GET', $this->appData()), 'The app data comes with the read of who is calling.');
    }

    public function test_a_tour_the_person_has_not_taken_is_drawn_as_none_taken(): void
    {
        $this->readAppData();
        $this->signInTeaching();
        $this->api->answer('GET', $this->appData(), 200, $this->appDataAnswer([]));

        $html = (string) $this->get(self::PRACTICE)->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-tour-taken="0" data-testid="tour"', $html);
    }

    public function test_the_tour_is_drawn_as_unknown_where_the_app_data_is_refused_or_the_member_system_is_away(): void
    {
        $this->readAppData();
        foreach ([
            'refused' => fn (): mixed => $this->api->answer('GET', $this->appData(), 403, A::refusal('permissionMissing', 'You may not read this.', permission: 'members.appData.mine.view')),
            'away' => fn (): mixed => $this->api->answer('GET', $this->appData(), 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.')),
        ] as $case => $script) {
            $this->drawAfresh();
            $this->signInTeaching();
            $script();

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

    public function test_take_the_tour_is_not_there_for_a_person_teaching_is_not_offered_to(): void
    {
        $this->signInTeaching(false);

        $this->get(self::TOUR)->assertNotFound();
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
     * Script a real class this evening that the person teaches, with one person registered.
     */
    private function scriptClass(): void
    {
        $id = A::id(self::CLASS_WORD);
        $this->api->fallback('GET', '/api/v1/events/'.$id, 200, C::event(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), [
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false],
            'instructors' => [['id' => $this->personId, 'etag' => '"r406c2e0a0fc28d39275160d6d6675079"', 'name' => 'Sample Member', 'photoUrl' => null]],
        ]));
        $this->api->fallback('GET', '/api/v1/events/'.$id.'/registrations', 200, A::list([[
            'id' => A::id('amy'),
            'etag' => '"r0e41a869fb43266cfd3bfd6f2c5d81de"', 'person' => ['id' => A::id('amyP'), 'etag' => '"r1066f47485bd66c0a574a4e5c1c5156e"', 'name' => 'Amy Arrived'], 'state' => 'confirmed', 'toSign' => [], 'guestCount' => 0,
            'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShowMeetingIds' => [],
        ]]));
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
    private function appDataAnswer(array $data): array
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
