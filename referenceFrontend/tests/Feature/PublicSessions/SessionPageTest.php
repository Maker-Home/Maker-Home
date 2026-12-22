<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\Enums\CalendarTone;
use App\Http\Controllers\Public\Classes\PublicProgramCard;
use App\Http\Controllers\Public\Sessions\JoinSide;
use App\Http\Controllers\Public\Sessions\MemberSide;
use App\Http\Controllers\Public\Sessions\NonmemberSide;
use App\Http\Controllers\Public\Sessions\SessionPanel;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\PricingLevelAnswers;

/**
 * One session's own page, `/sessions/{sessionId}` (docs/design.md EVT-2, EVT-12, EVT-28, SEC-16), drawn from
 * readSession as the scripted answers give it: for a visitor the two sides, each with its price, the
 * nonmember's form, the member's sign-in that comes back to the session, and the closing line under both;
 * for a person signed in one side with the price the server says they pay; one line in place of the sides
 * for a session nobody registers for; the facts, what it asks, a
 * move and a canceling; a session for members drawn whole to a caller outside its audience, with, for a
 * visitor, the two sides in place of registering, the reasons to join where they are written, the plans joined online with the way to joining
 * and the member's price with the sign-in, and for a person signed in outside its audience the plans alone; a
 * draft, a private session and an unknown id as the not-found page. Each stands by itself with script off.
 * The nonmember's side in each of its states is NonmemberRegisterTest.
 */
final class SessionPageTest extends PortalTestCase
{
    /** The session's id. */
    private string $sessionId;

    public function test_a_visitor_sees_the_panel_with_both_sides_their_prices_the_nonmembers_form_and_a_sign_in_that_comes_back_to_the_event(): void
    {
        $this->scriptEvent(['pricingLevels' => PricingLevelAnswers::one(self::money(2000), self::money(3500), self::money(1500))]);

        $here = $this->sessionPage($this->path());
        $response = $this->get($here);
        $html = self::assertPublicEventPage($response);
        $panel = self::part($html, 'eventPanel');

        $response->assertSee('<title>Sample class · Sample organization</title>', false);
        $this->assertSeeInOrder($panel, [
            'class="mh-page-header__back" href="http://localhost/"', 'Calendar</a>',
            '<h1 class="page-title" id="eventPanelTitle">Sample class</h1>',
            'badge bg-primary-lt">Sample category</span>',
            'When', 'Location', 'Area one', 'Length', '3 hours', 'Price', '$35.00', 'Member price', '$20.00', 'Seats', '8 of 8 left', 'Materials', '$15.00',
            '<p>Three hours at the bench.</p>', '<p>Bring closed shoes.</p>',
            'data-testid="eventActions"',
            'href="#eventRegisterMember" data-testid="eventRegisterJump">I am a member: sign in</a>',
            'data-testid="eventRegisterNonmember"', NonmemberSide::TITLE, NonmemberSide::LINE, '$35.00',
            'action="http://localhost/sessions/'.$this->sessionId.'/purchases"', 'Your name', '>Email</label>', '>Confirm email</label>', NonmemberSide::CONTINUE_PAID, NonmemberSide::AFTER_PAID,
            'data-testid="eventRegisterRule"', 'id="eventRegisterMember"', 'I am a member', 'Members pay the member price.', '$20.00',
            'Email address', 'Password', 'Sign in', 'Send me a sign-in link', 'Forgot your password?',
            'data-testid="eventPanelFoot">Cancel up to a day before for a full refund.',
        ]);
        $this->assertStringNotContainsString('data-mh-modal', $panel, 'The session\'s page is a page of its own, never a modal\'s.');
        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/sign-in/password" data-testid="eventSignIn">\s*<input type="hidden" name="_token" value="[^"]+"[^>]*>\s*<input type="hidden" name="returnTo" value="'.preg_quote($here, '#').'">#', $panel);
        $this->assertStringContainsString('href="/sign-in/link-request?returnTo='.rawurlencode($here).'"', $panel);
        $this->assertStringContainsString('href="http://localhost/sign-in?returnTo='.rawurlencode($here).'"', $html, 'The header\'s sign-in comes back here too.');
        $this->assertStringNotContainsString('guest', strtolower(strip_tags($panel)), 'The nonmember\'s side never says guest.');
        $this->assertStringNotContainsString('type="checkbox"', $panel, 'No tick anywhere.');
        $this->assertStringNotContainsString('You leave with', $panel);
        $this->assertStringNotContainsString('mh-register__price--good', $panel);
        $this->assertMatchesRegularExpression('#<p class="mh-register__price" data-testid="price">\s*\$20\.00\s*<small>for members</small>#', $panel, 'A member\'s price that is not nothing is drawn plain, with "for members" under it.');
        $this->assertMatchesRegularExpression('#<p class="mh-register__price" data-testid="price">\s*\$35\.00\s*</p>#', $panel, 'The nonmember\'s price has no note.');
        $this->assertStringNotContainsString('data-testid="portalNavigation"', $html);
        $this->assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/sessions/'.$this->sessionId), 'The page reads the session once.');
    }

    public function test_a_free_members_price_is_green_with_for_members_under_it_and_the_guests_price_is_the_nonmembers(): void
    {
        $this->scriptEvent();

        $panel = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventRegister');

        $this->assertMatchesRegularExpression('#mh-register__price mh-register__price--good" data-testid="price">\s*Free\s*<small>for members</small>#', $panel);
        $this->assertMatchesRegularExpression('#<p class="mh-register__price" data-testid="price">\s*\$40\.00\s*</p>#', $panel);
    }

    public function test_a_member_signed_in_sees_one_side_with_their_name_and_the_members_price_and_no_sign_in(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(self::money(16000), self::money(22000), null)]);

        $response = $this->get($this->sessionPage($this->path()));
        self::assertPortalPage($response);
        $panel = self::part((string) $response->getContent(), 'eventPanel');

        $this->assertSeeInOrder($panel, ['Sample class', 'data-testid="eventRegisterMember"', '<h2 class="mh-register__title" id="eventYoursTitle">Register</h2>', 'As Sample Member', '$160.00', '<small>member price</small>', MemberSide::UNKNOWN_WORDS]);
        $this->assertStringContainsString('mh-register--one', $panel);
        $this->assertStringNotContainsString('$220.00', self::part((string) $response->getContent(), 'eventRegister'), 'The side draws the price they pay; the facts draw both.');
        $this->assertStringNotContainsString(NonmemberSide::TITLE, $panel);
        $this->assertStringNotContainsString('mh-register__rule', $panel);
        $this->assertStringNotContainsString('I am a member', $panel);
        $this->assertStringNotContainsString('type="password"', $panel);
        $this->assertStringNotContainsString('/sign-in/password', $panel);
        $this->assertNothingToRegisterWith($panel);
    }

    public function test_a_person_signed_in_who_pays_the_nonmembers_price_sees_that_price_with_no_note(): void
    {
        $this->signInAsMember();
        $this->scriptEvent();

        $panel = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegister');

        $this->assertMatchesRegularExpression('#<p class="mh-register__price" data-testid="price">\s*\$40\.00\s*</p>#', $panel);
        $this->assertStringNotContainsString('member price', $panel);
    }

    public function test_a_class_in_two_areas_keeps_the_first_as_its_place_and_says_its_areas_on_a_line(): void
    {
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $area = static fn (string $word, string $name, ?CarbonImmutable $from = null, ?CarbonImmutable $until = null): array => [
            'area' => ['id' => A::id($word), 'etag' => '"r2333a69a7152af103834a4e005f9a5a5"', 'name' => $name], 'startsAt' => $from?->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $until?->format('Y-m-d\TH:i:s\Z'),
        ];
        $this->scriptEvent([...self::times($starts, $starts->addHours(3)), 'areas' => [$area('area', 'Area one', $starts, $starts->addHour()), $area('shop', 'Wood shop', $starts->addHour(), $starts->addHours(3))]]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventPanel');

        $this->assertStringContainsString('<p class="mh-session-page__line" data-testid="eventAreas">Area one 2:00–3:00 pm, then Wood shop 3:00–5:00 pm</p>', $panel);
    }

    public function test_an_event_nobody_registers_for_says_just_come_in_place_of_the_sides(): void
    {
        $this->scriptEvent([
            'etag' => '"ra1b0236748347f1587b02ac1df1e04b0"',
            'type' => 'event', 'program' => ['id' => 'EventPro', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'title' => 'Open night',
            'registration' => 'none', 'seats' => ['limit' => null, 'left' => null, 'status' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'pricingLevels' => PricingLevelAnswers::one(self::money(0), self::money(0), null),
        ]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventPanel');

        $this->assertSeeInOrder($panel, ['badge bg-success-lt">Drop-in</span>', 'badge bg-secondary-lt">Sample category</span>', 'Seats', 'No sign-up needed', '<p class="card-body mb-0" data-testid="eventWay">No sign-up needed. Just come.</p>']);
        $this->assertStringNotContainsString('data-testid="eventRegister"', $panel);
        $this->assertStringNotContainsString('<form', $panel);
        $this->assertStringNotContainsString('I am a member', $panel);
        $this->assertStringNotContainsString('Free', $panel);
    }

    public function test_an_event_at_a_place_elsewhere_that_nobody_registers_for_draws_its_place_as_plain_text_and_says_to_just_come(): void
    {
        $this->scriptEvent([
            'etag' => '"ra1b0236748347f1587b02ac1df1e04b0"',
            'type' => 'event', 'program' => ['id' => 'EventPro', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'],
            'place' => ['type' => 'elsewhere', 'area' => null, 'address' => null, 'words' => 'The <b>parking</b> lot'],
            'registration' => 'none', 'seats' => ['limit' => null, 'left' => null, 'status' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'pricingLevels' => PricingLevelAnswers::one(self::money(0), self::money(0), null),
        ]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventPanel');

        $this->assertStringContainsString('The &lt;b&gt;parking&lt;/b&gt; lot', $panel);
        $this->assertStringContainsString('<p class="card-body mb-0" data-testid="eventWay">No sign-up needed. Just come.</p>', $panel);
        $this->assertStringNotContainsString('data-testid="eventRegister"', $panel);
        $this->assertStringNotContainsString('<form', $panel);
    }

    public function test_an_online_event_says_online_and_a_class_with_no_limit_has_no_seats_fact(): void
    {
        $this->scriptEvent(['place' => ['type' => 'online', 'area' => null, 'address' => null, 'words' => null], 'seats' => ['limit' => null, 'left' => null, 'status' => 'noLimit', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]);

        $details = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventPanel');

        $this->assertMatchesRegularExpression('#Location</dt>\s*<dd class="mh-fact__value">\s*<span class="mh-fact__line">Online</span>#', $details);
        $this->assertStringNotContainsString('Seats', $details);
    }

    public function test_few_seats_left_are_drawn_amber(): void
    {
        $this->scriptEvent(['seats' => ['limit' => 8, 'left' => 3, 'status' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]);
        $few = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventFacts');
        $this->assertMatchesRegularExpression('#mh-fact__value mh-fact__value--attention">\s*<span class="mh-fact__line">3 of 8 left</span>#', $few);
    }

    public function test_a_full_class_says_full(): void
    {
        $this->scriptEvent(['seats' => ['limit' => 8, 'left' => 0, 'status' => 'full', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]);
        $full = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventFacts');
        $this->assertMatchesRegularExpression('#mh-fact__value mh-fact__value--attention">\s*<span class="mh-fact__line">Full</span>#', $full);
    }

    public function test_a_class_with_one_instructor_names_them_as_a_fact_that_is_no_link(): void
    {
        $this->scriptEvent(['instructors' => [['id' => A::id('avery'), 'etag' => '"rf4476588f3e67d276e966f3bf88b6570"', 'name' => 'Avery Example', 'photoUrl' => null]]]);
        $one = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventFacts');
        $this->assertMatchesRegularExpression('#Location</dt>.*Instructor</dt>\s*<dd class="mh-fact__value">\s*<span class="mh-fact__line mh-instructor" data-testid="eventInstructor">\s*<span>Avery Example</span>#s', $one);
        $this->assertStringNotContainsString('<a ', $one);
        $this->assertStringNotContainsString('<img', $one, 'An instructor who gave no photo is named alone.');
    }

    public function test_a_class_with_no_instructor_has_no_such_fact(): void
    {
        $this->scriptEvent(['instructors' => []]);
        $none = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventFacts');
        $this->assertStringNotContainsString('Instructor', $none);
    }

    public function test_a_class_with_several_instructors_names_each_in_the_order_answered_with_the_photo_each_gave_to_a_member_signed_in(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['priceFor' => 'member', 'instructors' => [['id' => A::id('blake'), 'etag' => '"rc5ac0e12db84d3db7672d27d29737f76"', 'name' => 'Blake Example', 'photoUrl' => 'https://server.example.org/api/v1/sessions/'.A::id('event').'/instructors/'.A::id('blake').'/photo?v=0123456789abcdef'], ['id' => A::id('avery'), 'etag' => '"rf4476588f3e67d276e966f3bf88b6570"', 'name' => 'Avery Example', 'photoUrl' => null]]]);

        $response = $this->get($this->sessionPage($this->path()));
        self::assertPortalPage($response);
        $details = self::part((string) $response->getContent(), 'eventFacts');

        $photo = '/photos/sessions/'.$this->sessionId.'/instructors/'.A::id('blake').'/photo?v=0123456789abcdef';
        $this->assertMatchesRegularExpression('#Instructors</dt>\s*<dd class="mh-fact__value">\s*'
            .'<span class="mh-fact__line mh-instructor" data-testid="eventInstructor">\s*<img class="mh-instructor__photo" src="'.preg_quote($photo, '#').'" alt="" loading="lazy">\s*<span>Blake Example</span>\s*</span>\s*'
            .'<span class="mh-fact__line mh-instructor" data-testid="eventInstructor">\s*<span>Avery Example</span>\s*</span>#', $details);
        $this->assertSame(1, substr_count($details, '<img'), 'Only the instructor who gave a photo has one beside their name.');
        $this->assertSame([], $this->api->callsTo('GET', $photo), 'The page reads no photo: the browser asks for each.');
    }

    public function test_a_seat_open_for_the_waiting_list_alone_says_until_when(): void
    {
        $until = (new \DateTimeImmutable('now +1 day', new \DateTimeZone('UTC')))->setTime(15, 30);
        $this->scriptEvent(['seats' => ['limit' => 8, 'left' => 1, 'status' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => $until->format('Y-m-d\TH:i:s\Z')]]);

        $page = self::assertPublicEventPage($this->get($this->sessionPage($this->path())));

        $this->assertStringContainsString('data-testid="eventWaitlist"', $page);
        $this->assertStringContainsString('A seat is open for the waiting list until ', $page);
    }

    public function test_what_an_event_asks_is_drawn_in_the_servers_words_and_a_move_as_one_sentence_with_the_sides_kept(): void
    {
        $this->scriptEvent([
            'asks' => [['type' => 'age', 'words' => 'Ages 16 and up'], ['type' => 'age', 'words' => 'Ages 16 and 17 come with a guardian'], ['type' => 'agreements', 'words' => 'You sign the liability waiver first.']],
            'move' => ['movedAt' => A::MOMENT, 'reason' => 'The room is being painted.'],
        ]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventPanel');

        $this->assertSeeInOrder($panel, [
            '<p class="mh-session-page__line" data-testid="eventAsks">Ages 16 and up. Ages 16 and 17 come with a guardian. You sign the liability waiver first.</p>',
            '<p class="fw-medium mb-0" data-testid="eventPanelNotice">Moved: The room is being painted.</p>',
            NonmemberSide::TITLE,
        ]);
    }

    public function test_a_class_that_requires_certifications_names_them_under_the_price(): void
    {
        $this->scriptEvent(['requiredCertifications' => [['id' => A::id('laser'), 'etag' => '"rd0dd2ff8707ec7d1fad1ad247fde7783"', 'name' => 'Laser engraver safety'], ['id' => A::id('shop'), 'etag' => '"r2b933e5f8427ca776c6a806755b4298b"', 'name' => 'Shop safety']]]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventPanel');

        $this->assertSeeInOrder($panel, ['data-testid="eventFacts"', '<p class="mh-session-page__line" data-testid="eventRequires">Requires: Laser engraver safety, Shop safety.</p>']);
    }

    public function test_a_class_that_grants_certifications_names_them_beside_what_it_requires(): void
    {
        $this->scriptEvent([
            'requiredCertifications' => [['id' => A::id('shop'), 'etag' => '"r2b933e5f8427ca776c6a806755b4298b"', 'name' => 'Shop safety']],
            'grantedCertifications' => [['id' => A::id('router'), 'etag' => '"r7355b044e52eec799bbb2bcdfd2798c2"', 'name' => 'CNC router'], ['id' => A::id('saw'), 'etag' => '"r53579aa8c13513f50c857f7a1b1fd17b"', 'name' => 'Track saw']],
        ]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventPanel');

        $this->assertSeeInOrder($panel, ['data-testid="eventRequires">Requires: Shop safety.</p>', '<p class="mh-session-page__line" data-testid="eventGrants">Grants: CNC router, Track saw.</p>']);
    }

    public function test_a_canceled_event_says_so_with_its_reason_and_draws_no_sides(): void
    {
        $this->scriptEvent(['cancellation' => ['canceledAt' => A::MOMENT, 'reason' => 'Snow.']]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventPanel');

        $this->assertStringContainsString('data-testid="eventPanelNotice">Canceled: Snow.</p>', $panel);
        $this->assertStringNotContainsString('mh-modal__sides', $panel);
        $this->assertStringNotContainsString('<form', $panel);
    }

    public function test_an_event_that_is_over_says_so_and_draws_no_sides(): void
    {
        $this->scriptEvent(['over' => true]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventPanel');

        $this->assertStringContainsString('data-testid="eventPanelNotice">This session is over.</p>', $panel);
        $this->assertStringNotContainsString('mh-modal__sides', $panel);
    }

    public function test_an_event_for_members_is_drawn_whole_to_a_visitor_with_the_plans_the_way_to_join_and_the_sign_in_in_place_of_registering(): void
    {
        $this->scriptMembersEvent();
        $this->scriptPlans();

        $here = $this->sessionPage($this->path());
        $response = $this->get($here);
        $html = self::assertPublicEventPage($response);
        $panel = self::part($html, 'eventPanel');

        $response->assertSee('<title>Members night · Sample organization</title>', false);
        $this->assertSeeInOrder($panel, [
            '<h1 class="page-title" id="eventPanelTitle">Members night</h1>', CalendarTone::Teaching->classes().'">'.PublicProgramCard::MEMBERS.'</span>',
            'data-testid="eventFacts"', 'When', '6:30 pm to 9:00 pm', 'Location', 'Area one', 'Member price', '$20.00', 'Seats', '8 of 8 left',
            'data-testid="eventText"', 'An evening at the bench.',
            'data-testid="eventRegisterNonmember"', JoinSide::TITLE, JoinSide::LINE, 'Sample monthly plan', '$50.00 a month', 'Sample yearly plan', '$500.00 a year',
            'href="/join" data-testid="eventJoinButton">'.JoinSide::BUTTON.'</a>',
            'data-testid="eventRegisterRule"',
            'data-testid="eventRegisterMember"', 'I am a member', '$20.00', SessionPanel::FOR_MEMBERS, 'Email address', 'Password', 'Sign in', 'Send me a sign-in link', 'Forgot your password?',
        ]);
        $this->assertStringContainsString('name="returnTo" value="'.$here.'"', $panel, 'The sign-in comes back to this session.');
        foreach (['>Price<', NonmemberSide::TITLE, 'Sample approved plan', 'Sample desk plan', 'eventJoinReasons'] as $absent) {
            $this->assertStringNotContainsString($absent, $panel);
        }
        $this->assertNothingToRegisterWith($panel);
        $this->assertStringNotContainsString('application/ld+json', $html, 'No Event markup.');
    }

    public function test_an_event_for_members_leads_its_side_for_joining_with_the_reasons_to_join_each_line_kept_and_no_markup_read(): void
    {
        $this->api->respond('GET', '/api/v1/organization', 200, ['etag' => '"rcec3e7e5121761884b030c96ab7fac6e"', ...A::organization(), 'reasonsToJoin' => "Tools for <b>members</b>.\nClasses & people who build things."]);
        $this->scriptMembersEvent();
        $this->scriptPlans();

        $panel = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventPanel');

        $this->assertSeeInOrder($panel, [
            JoinSide::TITLE, JoinSide::LINE,
            'data-testid="eventJoinReasons"', 'Tools for &lt;b&gt;members&lt;/b&gt;.<br>', 'Classes &amp; people who build things.',
            'Sample monthly plan', JoinSide::BUTTON, 'I am a member',
        ]);
        $this->assertStringNotContainsString('<b>members</b>', $panel);
    }

    public function test_an_event_for_members_whose_plans_cannot_be_read_still_leads_to_the_join_page(): void
    {
        $this->scriptMembersEvent();
        $this->api->respond('GET', '/api/v1/plans', 503, A::refusal('unavailable', 'This is not available just now.'));

        $panel = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventPanel');

        $this->assertSeeInOrder($panel, [JoinSide::TITLE, JoinSide::BUTTON, 'I am a member']);
        $this->assertStringNotContainsString('data-testid="eventJoinPlans"', $panel);
    }

    public function test_an_event_for_members_that_is_canceled_says_so_and_offers_no_side(): void
    {
        $this->scriptMembersEvent(['canceledAt' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'), 'reason' => 'The room is flooded.']);

        $panel = self::part(self::assertPublicEventPage($this->get($this->sessionPage($this->path()))), 'eventPanel');

        $this->assertStringContainsString('data-testid="eventPanelNotice">Canceled: The room is flooded.</p>', $panel);
        $this->assertStringNotContainsString('eventRegister', $panel);
    }

    public function test_an_event_for_members_is_drawn_whole_to_a_person_signed_in_outside_its_audience_with_the_plans_alone(): void
    {
        $this->signInAsMember();
        $this->scriptMembersEvent(null, ['priceFor' => 'nonmember', 'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => ['code' => 'audienceExcludes', 'words' => 'This event is for members, and you are not one now.'], 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false]]);
        $this->scriptPlans();

        $response = $this->get($this->sessionPage($this->path()));
        self::assertPortalPage($response);
        $panel = self::part((string) $response->getContent(), 'eventPanel');

        $this->assertSeeInOrder($panel, ['Members night', 'When', 'Location', 'Area one', JoinSide::TITLE, 'Sample monthly plan', '$50.00 a month', JoinSide::BUTTON]);
        $this->assertStringNotContainsString('<form', $panel);
        foreach (['I am a member', 'Password', 'mh-register__rule', 'eventRegisterNonmember', 'Register and pay'] as $absent) {
            $this->assertStringNotContainsString($absent, $panel, 'The left side alone: '.$absent);
        }
    }

    public function test_a_visitor_at_a_draft_or_private_event_is_refused_and_offered_sign_in(): void
    {
        foreach (['draftEvent', 'privateEvent'] as $word) {
            $this->sessionId = A::id($word);
            $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'events.session.view'));

            $response = $this->get($this->sessionPage($this->path()));

            $html = self::assertPublicEventPage($response, 403);
            $response->assertSee('data-code="permissionMissing"', false)->assertSeeText('You can\'t do that, or it doesn\'t exist.');
            $this->assertStringContainsString('href="http://localhost/sign-in?returnTo='.rawurlencode($this->path()).'"', $html, 'The sign-in comes back to the session.');
            $response->assertDontSee('data-mh-modal-body', false);
        }
    }

    public function test_a_member_at_an_event_they_may_not_view_reads_the_refusal_in_the_portal(): void
    {
        $this->signInAsMember();
        $this->sessionId = A::id('draftEvent');
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'events.session.view'));

        $response = $this->get($this->sessionPage($this->path()));

        self::assertPortalPage($response, 403);
        $response->assertSee('data-code="permissionMissing"', false)->assertSeeText('You can\'t do that, or it doesn\'t exist.');
    }

    public function test_an_id_the_server_has_no_event_for_is_the_not_found_page(): void
    {
        $this->sessionId = A::id('nobodysEvent');
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 404, A::refusal('notFound', 'There is no such session.'));

        $response = $this->get($this->sessionPage($this->path()));

        $response->assertNotFound();
        $response->assertDontSee('data-mh-modal-body', false);
        $response->assertDontSee('There is no such session.');
    }

    public function test_an_address_that_cannot_be_an_events_id_is_not_found_and_asks_the_api_nothing(): void
    {
        $this->get('/sessions/not-an-id')->assertNotFound();

        $this->assertSame([], array_values(array_filter($this->api->calls, static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/sessions'))));
    }

    public function test_a_refusal_that_is_neither_draws_the_servers_words(): void
    {
        $this->sessionId = A::id('busyEvent');
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 503, A::refusal('unavailable', 'The member system cannot answer now. Try again in a minute.'));

        $response = $this->get($this->sessionPage($this->path()));

        self::assertPublicEventPage($response, 503);
        $response->assertSee('data-code="unavailable"', false);
        $response->assertSee('The member system cannot answer now. Try again in a minute.');
        $response->assertDontSee('data-mh-modal-body', false);
    }

    public function test_the_page_is_a_page_of_its_own_with_no_calendar_under_it_and_the_home_entry_marked(): void
    {
        $this->scriptEvent();

        $html = self::assertPublicEventPage($this->get($this->sessionPage($this->path())));

        $this->assertStringNotContainsString('data-mh-modal-body', $html, 'The page is never a modal\'s body.');
        $this->assertStringNotContainsString('data-mh-modal-close', $html);
        $this->assertStringNotContainsString('Upcoming', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessions'), 'No calendar is read.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/categories'));
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost"\s+aria-current="page"\s*>\s*<span class="nav-link-title">Home</span>#', $html);
    }

    /**
     * Script readSession's answer for the session, a class for everyone that people register for here, with
     * these fields in place of its own.
     *
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    private function scriptEvent(array $fields = []): void
    {
        $this->sessionId = A::id('event');
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::given([
            'id' => $this->sessionId,
            'etag' => '"r2f18bab9c605557394ba5a31c6f580e0"',
            'title' => 'Sample class',
            'description' => "Three hours at the bench.\n\nBring closed shoes.",
            'type' => 'class',
            'program' => ['id' => A::id('program'), 'etag' => '"rabd89cca13daa1fe9d645a6102a7bca7"', 'name' => 'Sample program'],
            'categories' => [['id' => A::id('category'), 'etag' => '"r18bdf7b2ac4692446d3460d7555b362b"', 'name' => 'Sample category']],
            'audience' => 'everyone',
            'place' => ['type' => 'area', 'area' => ['id' => A::id('area'), 'etag' => '"r2333a69a7152af103834a4e005f9a5a5"', 'name' => 'Area one'], 'address' => null, 'words' => null],
            ...self::times($starts, $starts->addHours(3)),
            'registration' => 'here',
            'seats' => ['limit' => 8, 'left' => 8, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'pricingLevels' => PricingLevelAnswers::one(self::money(0), self::money(4000), null),
            'priceFor' => 'nonmember',
            'asks' => [],
            'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']],
            'agreementsAsked' => false,
            'over' => false,
            'move' => null,
            'cancellation' => null,
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'registrationClosesHoursBefore' => 0], 'yours' => null,
            ...$fields,
        ]));
    }

    /**
     * Script readSession to answer a session for members as the server answers a visitor: whole, priced
     * as a nonmember, an event in an area people register for here.
     *
     * @param  ?array{canceledAt: string, reason: string}  $cancellation  Its canceling; null for none.
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    private function scriptMembersEvent(?array $cancellation = null, array $fields = []): void
    {
        $this->sessionId = A::id('membersEvent');
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(18, 30);
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('membersEvent', 'Members night', $starts, [
            'etag' => '"r2f18bab9c605557394ba5a31c6f580e0"',
            'description' => 'An evening at the bench.',
            'type' => 'event',
            'categories' => [],
            'audience' => 'members',
            'endsAt' => $starts->addMinutes(150)->format(C::MOMENT),
            'cancellation' => $cancellation,
            ...$fields,
        ]));
    }

    /**
     * Script listPlans: two plans joined online, one that needs an admin's approval and one the public
     * cannot buy.
     */
    private function scriptPlans(): void
    {
        $plan = static fn (string $word, string $name, int $amount, string $term, array $fields = []): array => ['id' => A::id($word), 'etag' => '"re7ef7214c2083c039ef8874c8bc53da5"', 'name' => $name, 'price' => C::money($amount), 'term' => $term,
            'peopleCovered' => 1, 'gracePeriodSeconds' => 864000, 'firstTermStartsAfterProgram' => null, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => [], ...$fields];
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([
            $plan('monthlyPlan', 'Sample monthly plan', 5000, 'monthly'),
            $plan('approvedPlan', 'Sample approved plan', 9000, 'monthly', ['needsApproval' => true]),
            $plan('deskPlan', 'Sample desk plan', 7000, 'monthly', ['publicCanBuy' => false]),
            $plan('yearlyPlan', 'Sample yearly plan', 50000, 'yearly'),
        ]));
    }

    /**
     * The session's page's path.
     */
    private function path(): string
    {
        return '/sessions/'.$this->sessionId;
    }

    /**
     * A session's times as the API answers them.
     *
     * @param  CarbonImmutable  $starts  Its start, in UTC.
     * @param  CarbonImmutable  $ends  Its end, in UTC.
     * @return array{startsAt: string, endsAt: string, startsOn: string}
     */
    private static function times(CarbonImmutable $starts, CarbonImmutable $ends): array
    {
        return ['startsAt' => $starts->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $ends->format('Y-m-d\TH:i:s\Z'), 'startsOn' => $starts->format('Y-m-d')];
    }

    /**
     * An amount in US dollars, as the API answers it.
     *
     * @param  int  $amount  Minor units.
     * @return array{amount: int, currency: string}
     */
    private static function money(int $amount): array
    {
        return ['amount' => $amount, 'currency' => 'USD'];
    }

    /**
     * Assert that a visitor's page keeps the rules of every page: its status, the public layout, no style
     * attribute, no style element, no inline script, and the forgery token in every form.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @param  int  $status  The status it should have.
     * @return string The page.
     */
    private static function assertPublicEventPage(TestResponse $response, int $status = 200): string
    {
        $response->assertStatus($status);
        $html = (string) $response->getContent();
        self::assertStringContainsString('data-testid="publicNavigation"', $html);
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        self::assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)(?![^>]*application\/ld\+json)[^>]*>/i', $html, 'No inline script; the Event markup is a data block, not a script (POR-24).');
        preg_match_all('/<form\b[^>]*method="post"[^>]*>(.*?)<\/form>/is', $html, $forms);
        foreach ($forms[1] as $form) {
            self::assertStringContainsString('name="_token"', $form, 'Every form carries the forgery token.');
        }

        return $html;
    }

    /**
     * Assert that a panel holds nothing to register with: no button but Sign in, no field but the sign-in
     * form's, no tick and nothing about paying.
     *
     * @param  string  $panel  The panel.
     */
    private function assertNothingToRegisterWith(string $panel): void
    {
        preg_match_all('#<button\b[^>]*>(.*?)</button>#s', $panel, $buttons);
        $this->assertSame([], array_values(array_filter(array_map(static fn (string $words): string => trim(strip_tags($words)), $buttons[1]), static fn (string $words): bool => $words !== 'Sign in')));
        preg_match_all('#<input\b[^>]*\bname="([^"]+)"#', $panel, $fields);
        $this->assertSame([], array_values(array_diff($fields[1], ['_token', 'returnTo', 'address', 'password'])));
        foreach (['checkbox', 'Continue to payment', 'Register and pay', 'Card ending', 'Another card', 'liability waiver</a>', 'Cancel up to'] as $absent) {
            $this->assertStringNotContainsString($absent, $panel);
        }
    }

    /**
     * Assert that the parts are in the page in this order.
     *
     * @param  string  $html  The page or a part of it.
     * @param  list<string>  $parts  The parts, in order.
     */
    private function assertSeeInOrder(string $html, array $parts): void
    {
        $at = 0;
        foreach ($parts as $part) {
            $found = strpos($html, $part, $at);
            $this->assertNotFalse($found, 'In order: '.$part);
            $at = $found + strlen($part);
        }
    }

    /**
     * The element whose id is given, as the page draws it.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The element's id.
     */
    private static function part(string $html, string $id): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $element = $document->getElementById($id);
        if ($element === null) {
            $element = $document->querySelector('[data-testid="'.$id.'"]');
        }
        self::assertNotNull($element, 'The page draws '.$id.'.');

        return $document->saveHtml($element);
    }
}
