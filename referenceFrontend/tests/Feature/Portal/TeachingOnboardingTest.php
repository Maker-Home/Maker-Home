<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\RespondToModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Portal\RosterScreens;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * A class's page for its instructor, by its roster type (docs/design.md EVT-1, POR-12, MEM-22, EVT-9), with
 * the client faked: the screen chosen by the event's `rosterType`, and the standard roster for a key with no
 * screen and for none; on an Onboarding class the three groups, each row's line, button and More; Check in
 * in place, after which the row stands under Here with Onboard; Onboard disabled for a person who holds none
 * of the permissions the steps act with, and open to one who holds any; no Mark completed; no "Onboarded" anywhere where the server does not show it; and Submit's box.
 */
final class TeachingOnboardingTest extends PortalTestCase
{
    /** The class every test opens. */
    private const string CLASS_WORD = 'tourClass';

    /** What the person who teaches the tour holds, where they may onboard. */
    private const array ONBOARDS = ['members.identityCheck.create'];

    /** Now, for every test: noon of today, where the organization is. */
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
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/signatureRequests', 200, A::list([]));
        // The classes on today, where the card finds the practice class to offer its tour on.
        $this->api->fallback('GET', '/api/v1/events', 200, A::list([C::practice($this->now->modify('-10 minutes'))]));
    }

    /**
     * Sign in the person who teaches the class.
     *
     * @param  list<string>  $permissions  What they hold.
     */
    private function signInTeaching(array $permissions = self::ONBOARDS): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->sessionId, $permissions, 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * The class, of the roster type given, as readEvent answers it to its instructor.
     *
     * @param  ?string  $rosterType  Its roster type in force; null where the event answers none.
     * @param  string  $starts  When its one meeting starts today, as `H:i`.
     * @return array<string, mixed>
     */
    private function tour(?string $rosterType = 'onboarding', string $starts = '18:00'): array
    {
        $event = C::event(self::CLASS_WORD, 'New member tour', $this->now->setTimeFromTimeString($starts), [
            'etag' => '"rc7d47662730401311da95934bf234b74"',
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true],
            'instructors' => [['id' => A::id('signedIn'), 'etag' => '"ra104dd3e48cad8076d02a86757cd9de6"', 'name' => 'Sample Member', 'photoUrl' => null]],
            'registeredCount' => 4,
        ]);

        return $rosterType === null ? $event : [...$event, 'rosterType' => $rosterType];
    }

    /**
     * A registration as the roster lists it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  The person's name.
     * @param  ?bool  $onboarded  Whether they hold every certification required to enter; null where the server does not show it.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function registrant(string $word, string $name, ?bool $onboarded, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r4f9c153d4b7ab86b926fabfe35e84ff8"', 'person' => ['id' => A::id($word.'P'), 'etag' => '"r3b5cc76cc9747b1ef13be6ca73e66fc1"', 'name' => $name], 'state' => 'confirmed', 'toSign' => [], 'guestCount' => 0,
            'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShowMeetingIds' => [],
            ...($onboarded === null ? [] : ['courseCompleted' => $onboarded]), ...$fields,
        ];
    }

    /**
     * A check-in at the class's meeting, at 11:02.
     *
     * @param  string  $word  Its registration's word.
     * @param  string  $name  The person's name.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function checkIn(string $word, string $name, array $fields = []): array
    {
        $at = $this->now->setTime(11, 2)->format(C::MOMENT);

        return [
            'id' => A::id($word.'C'),
            'etag' => '"rf9b4373ec16080d623ab3b06b63de406"', 'meetingId' => A::id(self::CLASS_WORD.'m0'), 'eventRegistrationId' => A::id($word), 'person' => ['id' => A::id($word.'P'), 'etag' => '"r3b5cc76cc9747b1ef13be6ca73e66fc1"', 'name' => $name],
            'guestCount' => 0, 'guestsPresent' => 0, 'arrivedAt' => $at, 'checkedInAt' => $at, 'toSign' => [], 'late' => false, 'leftEarly' => false, 'credentialType' => null, ...$fields,
        ];
    }

    /**
     * Script the class's page: the class, its registrations and its check-ins at the meeting.
     *
     * @param  array<string, mixed>  $event  The class.
     * @param  list<array<string, mixed>>  $registrants  Its registrations.
     * @param  list<array<string, mixed>>  $checkIns  Its check-ins at the meeting.
     */
    private function scriptRoster(array $event, array $registrants, array $checkIns = []): void
    {
        $id = (string) $event['id'];
        $this->api->respond('GET', '/api/v1/events/'.$id, 200, $event);
        $this->api->respond('GET', '/api/v1/events/'.$id.'/registrations', 200, A::list($registrants));
        $this->api->respond('GET', '/api/v1/events/'.$id.'/checkIns', 200, A::list($checkIns));
    }

    /**
     * The roster's people: one waiting to sign, one not here yet who is onboarded, one here, and one
     * here who is onboarded.
     *
     * @param  bool  $shown  Whether the server shows who is onboarded.
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function people(bool $shown = true): array
    {
        $registrants = [
            self::registrant('wes', 'Wes Waiting', $shown ? false : null, ['etag' => '"r6bd31be7ccb99ffb9fe2425c82e91249"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
            self::registrant('nia', 'Nia Notyet', $shown ? true : null),
            self::registrant('hal', 'Hal Here', $shown ? false : null, ['attendance' => 'attended']),
            self::registrant('oli', 'Oli Olsen', $shown ? true : null, ['attendance' => 'attended']),
        ];
        $checkIns = [$this->checkIn('wes', 'Wes Waiting', ['etag' => '"rb2d3240688c29fd76c112eb5f8c2c541"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]), $this->checkIn('hal', 'Hal Here'), $this->checkIn('oli', 'Oli Olsen')];

        return [$registrants, $checkIns];
    }

    /**
     * The class's page at its meeting.
     */
    private static function card(): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id(self::CLASS_WORD.'m0');
    }

    /**
     * The address Onboard leads to for one person on the roster.
     *
     * @param  string  $word  Their registration's word.
     */
    private static function steps(string $word): string
    {
        return 'http://localhost/portal/onboarding/'.A::id($word.'P').'?class='.A::id(self::CLASS_WORD).'&amp;meeting='.A::id(self::CLASS_WORD.'m0');
    }

    /**
     * The row of one person, from its element to its end.
     *
     * @param  string  $html  The page.
     * @param  string  $word  Their registration's word.
     */
    private static function row(string $html, string $word): string
    {
        self::assertSame(1, preg_match('#<li[^>]*id="rosterRow-'.A::id($word).'".*?</li>#s', $html, $found), 'The page draws the row of '.$word.'.');

        return $found[0];
    }

    public function test_a_class_is_drawn_by_the_screen_of_its_roster_type_and_by_the_standard_roster_for_a_type_with_none_or_none_given(): void
    {
        [$registrants, $checkIns] = $this->people();
        $pages = [];
        foreach (['onboarding' => 'onboarding', 'standard' => RosterScreens::STANDARD, 'notInstalled' => 'fromAPlugin', 'none' => null] as $name => $type) {
            $this->api->forgetResponses();
            $this->signInTeaching();
            $this->scriptRoster($this->tour($type), $registrants, $checkIns);
            $pages[$name] = (string) $this->get(self::card())->assertOk()->getContent();
        }

        $this->assertStringContainsString('data-testid="rosterRowOnboard"', $pages['onboarding']);
        $this->assertStringNotContainsString('data-testid="tourOffer"', $pages['onboarding'], 'The card\'s guided tour is the standard roster\'s.');
        foreach (['standard', 'notInstalled', 'none'] as $name) {
            $this->assertStringNotContainsString('data-testid="rosterRowOnboard"', $pages[$name], $name);
            $this->assertStringNotContainsString('Onboarded', $pages[$name], $name);
            $this->assertStringContainsString('data-testid="tourOffer"', $pages[$name], $name);
        }
        $drawn = static fn (string $page): string => (string) preg_replace('#name="idempotencyKey" value="[0-9a-f]+"#', 'name="idempotencyKey"', InPlace::part($page, 'cardRoster'));
        $this->assertSame($drawn($pages['standard']), $drawn($pages['notInstalled']), 'A type with no screen is the standard roster.');
        $this->assertSame($drawn($pages['standard']), $drawn($pages['none']), 'So is an event that answers none.');
    }

    public function test_the_onboarding_screen_groups_its_people_and_draws_each_rows_line_button_and_more(): void
    {
        $this->signInTeaching();
        [$registrants, $checkIns] = $this->people();
        $this->scriptRoster($this->tour(), $registrants, $checkIns);

        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $roster = InPlace::part($html, 'cardRoster');

        $this->assertMatchesRegularExpression('#Waiting to sign \(1\).*rosterRow-'.A::id('wes').'.*Not here yet \(1\).*rosterRow-'.A::id('nia').'.*Here \(2\).*rosterRow-'.A::id('hal').'.*rosterRow-'.A::id('oli').'#s', $roster);
        $waiting = self::row($roster, 'wes');
        $this->assertStringContainsString('Show code to sign', $waiting);
        $this->assertStringNotContainsString('Onboard', $waiting);

        $notYet = self::row($roster, 'nia');
        $this->assertStringContainsString('<span class="mh-roster__mark" data-testid="rosterRowOnboarded">Onboarded</span>', $notYet);
        $this->assertStringContainsString('Check in<span class="visually-hidden"> Nia Notyet</span>', $notYet);
        $this->assertStringContainsString('data-testid="rosterRowMore"', $notYet);

        $here = self::row($roster, 'hal');
        $this->assertMatchesRegularExpression('#mh-roster__line" data-testid="rosterRowState">.*?<time [^>]*>11:02</time>#s', $here, 'The time stands in the line.');
        $this->assertStringNotContainsString('Onboarded', $here);
        $this->assertStringContainsString('<a class="btn btn-primary" href="'.self::steps('hal').'" data-testid="rosterRowOnboard">Onboard<span class="visually-hidden"> Hal Here</span></a>', $here);
        $this->assertStringContainsString('data-testid="rosterRowMore"', $here);

        $onboarded = self::row($roster, 'oli');
        $this->assertMatchesRegularExpression('#<time [^>]*>11:02</time></span>\s*<span class="mh-roster__mark" data-testid="rosterRowOnboarded">· Onboarded</span>#', $onboarded);
        $this->assertStringContainsString('<a class="btn btn-outline-primary" href="'.self::steps('oli').'" data-testid="rosterRowOnboard">Open<span class="visually-hidden"> Oli Olsen</span></a>', $onboarded);
        $this->assertStringContainsString('data-testid="rosterRowMore"', $onboarded);
    }

    public function test_a_person_waiting_to_sign_or_not_signed_yet_reads_no_onboarded_though_they_hold_what_entering_requires(): void
    {
        $this->signInTeaching();
        $this->scriptRoster($this->tour(), [
            self::registrant('wes', 'Wes Waiting', true, ['etag' => '"r6bd31be7ccb99ffb9fe2425c82e91249"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
            self::registrant('una', 'Una Unsigned', true, ['etag' => '"r6bd31be7ccb99ffb9fe2425c82e91249"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
        ], [$this->checkIn('wes', 'Wes Waiting', ['etag' => '"rb2d3240688c29fd76c112eb5f8c2c541"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]])]);

        $roster = InPlace::part((string) $this->get(self::card())->assertOk()->getContent(), 'cardRoster');

        $this->assertStringContainsString('Waiting to sign (1)', $roster);
        $this->assertStringContainsString('Not signed yet', self::row($roster, 'una'));
        $this->assertStringNotContainsString('Onboarded', $roster);
    }

    public function test_more_opens_the_cards_own_sheet_with_no_show_for_a_person_not_here_and_late_left_early_and_undo_for_one_here(): void
    {
        $this->signInTeaching();
        [$registrants, $checkIns] = $this->people();
        $this->scriptRoster($this->tour(), $registrants, $checkIns);
        $base = self::card().'/registrations/';

        $roster = InPlace::part((string) $this->get(self::card())->assertOk()->getContent(), 'cardRoster');
        $this->assertStringContainsString('href="'.$base.A::id('nia').'" data-mh-modal="" data-mh-tour-target="rowMore" data-mh-target="'.ShowTeachingCard::ROSTER.'"', $roster);
        $this->scriptRoster($this->tour(), $registrants, $checkIns);
        $this->get($base.A::id('nia'))->assertOk()->assertSee('data-testid="rosterSheetNoShow"', false);
        $this->scriptRoster($this->tour(), $registrants, $checkIns);
        $this->get($base.A::id('hal'))->assertOk()->assertSee('data-testid="rosterSheetLate"', false)->assertSee('data-testid="rosterSheetLeftEarly"', false)->assertSee('data-testid="rosterSheetUndoCheckIn"', false);
    }

    public function test_check_in_in_place_moves_the_row_under_here_with_onboard(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns', 201, $this->checkIn('nia', 'Nia Notyet'));
        $this->scriptRoster($this->tour(), [self::registrant('nia', 'Nia Notyet', false, ['attendance' => 'attended'])], [$this->checkIn('nia', 'Nia Notyet')]);

        $this->call('POST', self::card().'/registrations/'.A::id('nia').'/checkIn', ['idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowTeachingCard::ROSTER, self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::ROSTER))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowTeachingCard::ROSTER);
        $this->assertMatchesRegularExpression('#Here \(1\).*id="rosterRow-'.A::id('nia').'".*data-testid="rosterRowOnboard">Onboard<#s', $parts['cardRoster']);
        $this->assertStringNotContainsString('data-testid="done"', $html, 'The roster drawn again shows the check-in: nothing more is said.');
        $this->assertStringNotContainsString('Not here yet', $parts['cardRoster']);
    }

    public function test_every_press_of_the_roster_names_the_cards_parts_and_onboard_is_a_link_to_another_page(): void
    {
        $this->signInTeaching();
        [$registrants, $checkIns] = $this->people();
        $this->scriptRoster($this->tour(), $registrants, $checkIns);

        $roster = InPlace::part((string) $this->get(self::card())->assertOk()->getContent(), 'cardRoster');

        $forms = preg_match_all('#<form [^>]*>#', $roster, $found);
        $this->assertGreaterThan(0, $forms);
        foreach ($found[0] as $form) {
            $this->assertStringContainsString('data-mh-target="'.ShowTeachingCard::ROSTER.'"', $form);
        }
        $this->assertSame(0, preg_match('#data-mh-modal[^>]*data-testid="rosterRowOnboard"#', $roster), 'Onboard opens a page of its own.');
    }

    public function test_onboard_and_open_are_drawn_disabled_for_a_person_who_holds_none_of_the_steps_permissions(): void
    {
        $this->signInTeaching([]);
        [$registrants, $checkIns] = $this->people();
        $this->scriptRoster($this->tour(), $registrants, $checkIns);

        $card = $this->get(self::card())->assertOk();

        self::assertControlDisabled($card, 'rosterRowOnboard');
        $card->assertSee('>Onboard<span class="visually-hidden">', false)->assertSee('>Open<span class="visually-hidden">', false)
            ->assertDontSee('/portal/onboarding/', false);
    }

    public function test_onboard_is_open_to_a_person_who_holds_any_permission_a_step_acts_with(): void
    {
        $this->signInTeaching(['members.courseField.edit']);
        [$registrants, $checkIns] = $this->people();
        $this->scriptRoster($this->tour(), $registrants, $checkIns);

        $card = $this->get(self::card())->assertOk();

        $card->assertSee('data-testid="rosterRowOnboard">Onboard<', false)->assertSee('/portal/onboarding/', false);
    }

    public function test_the_onboarding_page_draws_no_mark_completed_though_the_class_grants_a_certification(): void
    {
        $this->signInTeaching();
        [$registrants, $checkIns] = $this->people();
        $event = [...$this->tour('onboarding', '09:00'), 'grantedCertifications' => [['id' => A::id('router'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'Orientation']]];
        $this->scriptRoster($event, $registrants, $checkIns);

        $html = (string) $this->get(self::card())->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="rosterRowOnboard">Onboard<', $html);
        $this->assertStringNotContainsString('Mark completed', $html);
        $this->assertStringNotContainsString('rosterRowCompletion', $html);
    }

    public function test_where_the_server_does_not_show_who_is_onboarded_no_row_says_it_and_every_person_here_has_onboard(): void
    {
        $this->signInTeaching();
        [$registrants, $checkIns] = $this->people(false);
        $this->scriptRoster($this->tour('onboarding', '11:00'), $registrants, $checkIns);

        $html = (string) $this->get(self::card())->assertOk()->getContent();

        $this->assertStringNotContainsString('Onboarded', $html);
        $this->assertStringNotContainsString('onboarded', $html);
        $this->assertSame(2, substr_count($html, 'data-testid="rosterRowOnboard">Onboard<'));
        $this->assertStringContainsString('data-testid="submitCounts">2 here, 2 did not come.</p>', $html);
    }

    public function test_submit_attendances_box_counts_here_did_not_come_and_onboarded(): void
    {
        $this->signInTeaching();
        [$registrants, $checkIns] = $this->people();
        $this->scriptRoster($this->tour('onboarding', '11:00'), $registrants, $checkIns);

        $this->get(self::card())->assertOk()->assertSee('data-testid="submitCounts">2 here, 2 did not come, 2 onboarded.</p>', false);
    }
}
