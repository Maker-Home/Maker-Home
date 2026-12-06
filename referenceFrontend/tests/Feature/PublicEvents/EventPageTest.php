<?php

declare(strict_types=1);

namespace Tests\Feature\PublicEvents;

use App\Http\Controllers\Public\Events\EventPanel;
use App\Http\Controllers\Public\Events\JoinSide;
use App\Http\Controllers\Public\Events\MemberSide;
use App\Http\Controllers\Public\Events\NonmemberSide;
use App\Http\Controllers\Public\Events\ShowEvent;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * One event's own page, `/events/{eventId}` (docs/design.md EVT-2, EVT-12, EVT-28, SEC-16), drawn from
 * readEvent as the scripted answers give it: for a visitor the two sides, each with its price, the
 * nonmember's form, the member's sign-in that comes back to the event, and the closing line under both;
 * for a person signed in one side with the price the server says they pay; one line in place of the sides
 * for an event nobody registers for; the facts, what it asks, a
 * move and a canceling; an event for members answered in its short form, with its title, when it is, the
 * server's sentence and, for a visitor, the two sides, the reasons to join where they are written, the plans joined online with the way to joining
 * and the sign-in, and for a person signed in outside its audience the plans alone, and nothing else of it; a
 * draft, a private event and an unknown id as the not-found page. Each stands by itself with script off.
 * The nonmember's side in each of its states is NonmemberRegisterTest.
 */
final class EventPageTest extends PortalTestCase
{
    /** The event's id. */
    private string $eventId;

    public function test_a_visitor_sees_the_panel_with_both_sides_their_prices_the_nonmembers_form_and_a_sign_in_that_comes_back_to_the_event(): void
    {
        $this->scriptEvent(['pricingLevels' => PricingLevelAnswers::one(self::money(2000), self::money(3500), self::money(1500))]);

        $response = $this->get($this->path());
        $html = self::assertPublicEventPage($response);
        $panel = self::part($html, 'eventPanel');

        $response->assertSee('<title>Sample class · Sample organization</title>', false);
        $this->assertSeeInOrder($panel, [
            'data-mh-modal-address', 'data-mh-modal-body',
            'href="http://localhost/" data-mh-modal-close="" aria-label="Close"',
            'badge bg-primary-lt">Sample category</span>',
            '<h1 class="mh-modal__heading" id="eventPanelTitle">Sample class</h1>',
            '<p>Three hours at the bench.</p>', '<p>Bring closed shoes.</p>',
            'When', 'Location', 'Area one', 'Seats', '8 of 8 left', 'Materials', '$15.00',
            'href="#eventRegisterMember" data-testid="eventPanelJump">I am a member: sign in</a>',
            'data-testid="eventRegisterNonmember"', NonmemberSide::TITLE, NonmemberSide::LINE, '$35.00',
            'action="http://localhost/events/'.$this->eventId.'/purchases"', 'Your name', '>Email</label>', '>Confirm email</label>', NonmemberSide::CONTINUE_PAID, NonmemberSide::AFTER_PAID,
            'data-testid="eventRegisterRule"', 'id="eventRegisterMember"', 'I am a member', 'Members pay the member price.', '$20.00',
            'Email address', 'Password', 'Sign in', 'Send me a sign-in link', 'Forgot your password?',
            'data-testid="eventPanelFoot">Cancel up to a day before for a full refund.',
        ]);
        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/signIn/password" data-testid="eventSignIn">\s*<input type="hidden" name="_token" value="[^"]+"[^>]*>\s*<input type="hidden" name="returnTo" value="'.preg_quote($this->path(), '#').'">#', $panel);
        $this->assertStringContainsString('href="/signIn?returnTo='.rawurlencode($this->path()).'#withLinkTitle"', $panel);
        $this->assertStringContainsString('href="http://localhost/signIn?returnTo='.rawurlencode($this->path()).'"', $html, 'The header\'s sign-in comes back here too.');
        $this->assertStringNotContainsString('guest', strtolower(strip_tags($panel)), 'The nonmember\'s side never says guest.');
        $this->assertStringNotContainsString('type="checkbox"', $panel, 'No tick anywhere.');
        $this->assertStringNotContainsString('You leave with', $panel);
        $this->assertStringNotContainsString('mh-register__price--good', $panel);
        $this->assertMatchesRegularExpression('#<p class="mh-register__price" data-testid="price">\s*\$20\.00\s*<small>for members</small>#', $panel, 'A member\'s price that is not nothing is drawn plain, with "for members" under it.');
        $this->assertMatchesRegularExpression('#<p class="mh-register__price" data-testid="price">\s*\$35\.00\s*</p>#', $panel, 'The nonmember\'s price has no note.');
        $this->assertStringNotContainsString('data-testid="portalNavigation"', $html);
        $this->assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/events/'.$this->eventId), 'The page reads the event once.');
    }

    public function test_a_free_members_price_is_green_with_for_members_under_it_and_the_guests_price_is_the_nonmembers(): void
    {
        $this->scriptEvent();

        $panel = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventRegister');

        $this->assertMatchesRegularExpression('#mh-register__price mh-register__price--good" data-testid="price">\s*Free\s*<small>for members</small>#', $panel);
        $this->assertMatchesRegularExpression('#<p class="mh-register__price" data-testid="price">\s*\$40\.00\s*</p>#', $panel);
    }

    public function test_a_member_signed_in_sees_one_side_with_their_name_and_the_members_price_and_no_sign_in(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(self::money(16000), self::money(22000), null)]);

        $response = $this->get($this->path());
        self::assertPortalPage($response);
        $panel = self::part((string) $response->getContent(), 'eventPanel');

        $this->assertSeeInOrder($panel, ['Sample class', 'data-testid="eventRegisterMember"', '<h2 class="mh-register__title" id="eventYoursTitle">Register</h2>', 'As Sample Member', '$160.00', '<small>member price</small>', MemberSide::UNKNOWN_WORDS]);
        $this->assertStringContainsString('mh-register--one', $panel);
        $this->assertStringNotContainsString('$220.00', $panel);
        $this->assertStringNotContainsString(NonmemberSide::TITLE, $panel);
        $this->assertStringNotContainsString('mh-register__rule', $panel);
        $this->assertStringNotContainsString('I am a member', $panel);
        $this->assertStringNotContainsString('type="password"', $panel);
        $this->assertStringNotContainsString('/signIn/password', $panel);
        $this->assertNothingToRegisterWith($panel);
    }

    public function test_a_person_signed_in_who_pays_the_nonmembers_price_sees_that_price_with_no_note(): void
    {
        $this->signInAsMember();
        $this->scriptEvent();

        $panel = self::part((string) $this->get($this->path())->assertOk()->getContent(), 'eventRegister');

        $this->assertMatchesRegularExpression('#<p class="mh-register__price" data-testid="price">\s*\$40\.00\s*</p>#', $panel);
        $this->assertStringNotContainsString('member price', $panel);
    }

    public function test_a_class_in_two_areas_keeps_the_first_as_its_place_and_says_each_meetings_areas_on_a_line(): void
    {
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $area = static fn (string $word, string $name, ?CarbonImmutable $from = null, ?CarbonImmutable $until = null): array => [
            'area' => ['id' => A::id($word), 'etag' => '"r2333a69a7152af103834a4e005f9a5a5"', 'name' => $name], 'startsAt' => $from?->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $until?->format('Y-m-d\TH:i:s\Z'),
        ];
        $this->scriptEvent(['meetings' => [[...self::meeting($starts, $starts->addHours(3)), 'areas' => [$area('area', 'Area one', $starts, $starts->addHour()), $area('shop', 'Wood shop', $starts->addHour(), $starts->addHours(3))]]]]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventPanel');

        $this->assertStringContainsString('<ul class="list-unstyled mb-2" data-testid="eventMeetingAreas">', $panel);
        $this->assertStringContainsString('<li>Area one 2:00–3:00 pm, then Wood shop 3:00–5:00 pm</li>', $panel);
    }

    public function test_an_event_nobody_registers_for_says_just_come_in_place_of_the_sides(): void
    {
        $this->scriptEvent([
            'etag' => '"ra1b0236748347f1587b02ac1df1e04b0"',
            'type' => 'generalEvent', 'course' => null, 'title' => 'Open night',
            'registration' => 'none', 'seats' => ['limit' => null, 'left' => null, 'standing' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'pricingLevels' => PricingLevelAnswers::one(self::money(0), self::money(0), null),
        ]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventPanel');

        $this->assertSeeInOrder($panel, ['badge bg-success-lt">Drop-in</span>', 'badge bg-secondary-lt">Sample category</span>', 'Open night', 'Seats', 'No sign-up needed', '<p data-testid="eventWay">No sign-up needed. Just come.</p>']);
        $this->assertStringNotContainsString('data-testid="eventRegister"', $panel);
        $this->assertStringNotContainsString('<form', $panel);
        $this->assertStringNotContainsString('I am a member', $panel);
        $this->assertStringNotContainsString('Free', $panel);
    }

    public function test_an_event_at_a_place_elsewhere_that_nobody_registers_for_draws_its_place_as_plain_text_and_says_to_just_come(): void
    {
        $this->scriptEvent([
            'etag' => '"ra1b0236748347f1587b02ac1df1e04b0"',
            'type' => 'generalEvent', 'course' => null,
            'place' => ['type' => 'elsewhere', 'area' => null, 'address' => null, 'words' => 'The <b>parking</b> lot'],
            'registration' => 'none', 'seats' => ['limit' => null, 'left' => null, 'standing' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'pricingLevels' => PricingLevelAnswers::one(self::money(0), self::money(0), null),
        ]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventPanel');

        $this->assertStringContainsString('The &lt;b&gt;parking&lt;/b&gt; lot', $panel);
        $this->assertStringContainsString('<p data-testid="eventWay">No sign-up needed. Just come.</p>', $panel);
        $this->assertStringNotContainsString('data-testid="eventRegister"', $panel);
        $this->assertStringNotContainsString('<form', $panel);
    }

    public function test_an_online_event_says_online_and_a_class_with_no_limit_has_no_seats_fact(): void
    {
        $this->scriptEvent(['place' => ['type' => 'online', 'area' => null, 'address' => null, 'words' => null], 'seats' => ['limit' => null, 'left' => null, 'standing' => 'noLimit', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]);

        $facts = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventPanel');

        $this->assertMatchesRegularExpression('#Location</dt>\s*<dd class="mh-fact__value">\s*<span class="mh-fact__line">Online</span>#', $facts);
        $this->assertStringNotContainsString('Seats', $facts);
    }

    public function test_a_series_says_its_type_and_count_from_its_first_day_and_each_meetings_day_in_the_organizations_time(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization($zone->getName()));
        $first = CarbonImmutable::now('UTC')->startOfDay()->addDays(9)->setTime(3, 30);
        $meetings = array_map(static fn (int $week): array => self::meeting($first->addWeeks($week), $first->addWeeks($week)->addMinutes(150)), [0, 1, 2]);
        $this->scriptEvent(['meetings' => $meetings]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventPanel');

        $local = $first->setTimezone($zone);
        $days = array_map(static fn (int $week): string => $local->addWeeks($week)->format('D j F'), [0, 1, 2]);
        $this->assertStringContainsString('badge bg-primary-lt">Class · 3 '.$local->format('l').'s</span>', $panel);
        $this->assertStringContainsString('badge bg-secondary-lt">Sample category</span>', $panel, 'Its category follows the first mark.');
        $this->assertStringContainsString('<span class="mh-fact__line">From '.$days[0].'</span>', $panel);
        $this->assertStringContainsString('<span class="mh-fact__line">'.$local->format('g:i a').' to '.$local->addMinutes(150)->format('g:i a').'</span>', $panel);
        $this->assertStringContainsString('<p class="mh-modal__notice" data-testid="eventMeetings">Meets on '.$days[0].', '.$days[1].' and '.$days[2].'.</p>', $panel);
        $this->assertNotSame($first->format('D j F'), $days[0], 'The evening\'s day where the organization is, which is already the next day in UTC.');
    }

    public function test_few_seats_left_are_drawn_amber(): void
    {
        $this->scriptEvent(['seats' => ['limit' => 8, 'left' => 3, 'standing' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]);
        $few = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventFacts');
        $this->assertMatchesRegularExpression('#mh-fact__value mh-fact__value--attention">\s*<span class="mh-fact__line">3 of 8 left</span>#', $few);
    }

    public function test_a_full_class_says_full(): void
    {
        $this->scriptEvent(['seats' => ['limit' => 8, 'left' => 0, 'standing' => 'full', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]);
        $full = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventFacts');
        $this->assertMatchesRegularExpression('#mh-fact__value mh-fact__value--attention">\s*<span class="mh-fact__line">Full</span>#', $full);
    }

    public function test_a_class_with_one_instructor_names_them_as_a_fact_that_is_no_link(): void
    {
        $this->scriptEvent(['instructors' => [['id' => A::id('avery'), 'etag' => '"rf4476588f3e67d276e966f3bf88b6570"', 'name' => 'Avery Example', 'photoUrl' => null]]]);
        $one = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventFacts');
        $this->assertMatchesRegularExpression('#Location</dt>.*Instructor</dt>\s*<dd class="mh-fact__value">\s*<span class="mh-fact__line mh-instructor" data-testid="eventInstructor">\s*<span>Avery Example</span>#s', $one);
        $this->assertStringNotContainsString('<a ', $one);
        $this->assertStringNotContainsString('<img', $one, 'An instructor who gave no photo is named alone.');
    }

    public function test_a_class_with_no_instructor_has_no_such_fact(): void
    {
        $this->scriptEvent(['instructors' => []]);
        $none = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventFacts');
        $this->assertStringNotContainsString('Instructor', $none);
    }

    public function test_a_class_with_several_instructors_names_each_in_the_order_answered_with_the_photo_each_gave_to_a_member_signed_in(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['priceFor' => 'member', 'instructors' => [['id' => A::id('blake'), 'etag' => '"rc5ac0e12db84d3db7672d27d29737f76"', 'name' => 'Blake Example', 'photoUrl' => 'https://server.example.org/api/v1/events/'.A::id('event').'/instructors/'.A::id('blake').'/photo?v=0123456789abcdef'], ['id' => A::id('avery'), 'etag' => '"rf4476588f3e67d276e966f3bf88b6570"', 'name' => 'Avery Example', 'photoUrl' => null]]]);

        $response = $this->get($this->path());
        self::assertPortalPage($response);
        $facts = self::part((string) $response->getContent(), 'eventFacts');

        $photo = '/photos/events/'.$this->eventId.'/instructors/'.A::id('blake').'/photo?v=0123456789abcdef';
        $this->assertMatchesRegularExpression('#Instructors</dt>\s*<dd class="mh-fact__value">\s*'
            .'<span class="mh-fact__line mh-instructor" data-testid="eventInstructor">\s*<img class="mh-instructor__photo" src="'.preg_quote($photo, '#').'" alt="" loading="lazy">\s*<span>Blake Example</span>\s*</span>\s*'
            .'<span class="mh-fact__line mh-instructor" data-testid="eventInstructor">\s*<span>Avery Example</span>\s*</span>#', $facts);
        $this->assertSame(1, substr_count($facts, '<img'), 'Only the instructor who gave a photo has one beside their name.');
        $this->assertSame([], $this->api->callsTo('GET', $photo), 'The page reads no photo: the browser asks for each.');
    }

    public function test_a_seat_open_for_the_waiting_list_alone_says_until_when(): void
    {
        $until = (new \DateTimeImmutable('now +1 day', new \DateTimeZone('UTC')))->setTime(15, 30);
        $this->scriptEvent(['seats' => ['limit' => 8, 'left' => 1, 'standing' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => $until->format('Y-m-d\TH:i:s\Z')]]);

        $page = self::assertPublicEventPage($this->get($this->path()));

        $this->assertStringContainsString('data-testid="eventWaitlist"', $page);
        $this->assertStringContainsString('A seat is open for the waiting list until ', $page);
    }

    public function test_what_an_event_asks_is_drawn_in_the_servers_words_and_a_move_as_one_sentence_with_the_sides_kept(): void
    {
        $this->scriptEvent([
            'asks' => [['type' => 'age', 'words' => 'Ages 16 and up'], ['type' => 'age', 'words' => 'Ages 16 and 17 come with a guardian'], ['type' => 'agreements', 'words' => 'You sign the liability waiver first.']],
            'move' => ['movedAt' => A::MOMENT, 'reason' => 'The room is being painted.'],
        ]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventPanel');

        $this->assertSeeInOrder($panel, [
            '<p class="mh-modal__notice" data-testid="eventAsks">Ages 16 and up. Ages 16 and 17 come with a guardian. You sign the liability waiver first.</p>',
            '<p class="mh-modal__notice" data-testid="eventPanelNotice">Moved: The room is being painted.</p>',
            NonmemberSide::TITLE,
        ]);
    }

    public function test_a_class_that_requires_certifications_names_them_under_the_price(): void
    {
        $this->scriptEvent(['requiredCertifications' => [['id' => A::id('laser'), 'etag' => '"rd0dd2ff8707ec7d1fad1ad247fde7783"', 'name' => 'Laser cutter safety'], ['id' => A::id('shop'), 'etag' => '"r2b933e5f8427ca776c6a806755b4298b"', 'name' => 'Shop safety']]]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventPanel');

        $this->assertSeeInOrder($panel, ['data-testid="eventFacts"', '<p class="mh-modal__notice" data-testid="eventRequires">Requires: Laser cutter safety, Shop safety.</p>']);
    }

    public function test_a_class_that_grants_certifications_names_them_beside_what_it_requires(): void
    {
        $this->scriptEvent([
            'requiredCertifications' => [['id' => A::id('shop'), 'etag' => '"r2b933e5f8427ca776c6a806755b4298b"', 'name' => 'Shop safety']],
            'grantedCertifications' => [['id' => A::id('router'), 'etag' => '"r7355b044e52eec799bbb2bcdfd2798c2"', 'name' => 'Router table'], ['id' => A::id('saw'), 'etag' => '"r53579aa8c13513f50c857f7a1b1fd17b"', 'name' => 'Table saw']],
        ]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventPanel');

        $this->assertSeeInOrder($panel, ['data-testid="eventRequires">Requires: Shop safety.</p>', '<p class="mh-modal__notice" data-testid="eventGrants">Grants: Router table, Table saw.</p>']);
    }

    public function test_a_canceled_event_says_so_with_its_reason_and_draws_no_sides(): void
    {
        $this->scriptEvent(['cancellation' => ['canceledAt' => A::MOMENT, 'reason' => 'Snow.']]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventPanel');

        $this->assertStringContainsString('data-testid="eventPanelNotice">Canceled: Snow.</p>', $panel);
        $this->assertStringNotContainsString('mh-modal__sides', $panel);
        $this->assertStringNotContainsString('<form', $panel);
    }

    public function test_an_event_that_is_over_says_so_and_draws_no_sides(): void
    {
        $this->scriptEvent(['over' => true]);

        $panel = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventPanel');

        $this->assertStringContainsString('data-testid="eventPanelNotice">This event is over.</p>', $panel);
        $this->assertStringNotContainsString('mh-modal__sides', $panel);
    }

    public function test_an_event_for_members_answered_short_to_a_visitor_draws_two_sides_the_plans_with_the_way_to_join_and_the_sign_in(): void
    {
        $this->scriptMembersEvent();
        $this->scriptPlans();

        $response = $this->get($this->path());
        $html = self::assertPublicEventPage($response);
        $panel = self::part($html, 'eventPanel');

        $response->assertSee('<title>Members night · Sample organization</title>', false);
        $this->assertSeeInOrder($panel, [
            'data-mh-modal-address', 'data-mh-modal-body', 'badge bg-secondary-lt">'.EventPanel::FOR_MEMBERS.'</span>',
            '<h1 class="mh-modal__heading" id="eventPanelTitle">Members night</h1>',
            'data-testid="eventFacts"', 'When', '6:30 pm to 9:00 pm',
            'data-testid="eventPanelNotice">This is for members.</p>',
            'data-testid="eventRegisterNonmember"', JoinSide::TITLE, JoinSide::LINE, 'Sample monthly plan', '$50.00 a month', 'Sample yearly plan', '$500.00 a year',
            'href="/join" data-testid="eventJoinButton">'.JoinSide::BUTTON.'</a>',
            'data-testid="eventRegisterRule"',
            'data-testid="eventRegisterMember"', 'I am a member', 'Email address', 'Password', 'Sign in', 'Send me a sign-in link', 'Forgot your password?',
        ]);
        $this->assertStringContainsString('name="returnTo" value="'.$this->path().'"', $panel, 'The sign-in comes back to this event.');
        foreach (['Location', 'Seats', NonmemberSide::TITLE, 'Sample approved plan', 'Sample desk plan', 'eventJoinReasons'] as $absent) {
            $this->assertStringNotContainsString($absent, $panel);
        }
        $this->assertNothingToRegisterWith($panel);
    }

    public function test_an_event_for_members_leads_its_side_for_joining_with_the_reasons_to_join_each_line_kept_and_no_markup_read(): void
    {
        $this->api->answer('GET', '/api/v1/organization', 200, ['etag' => '"rcec3e7e5121761884b030c96ab7fac6e"', ...A::organization(), 'reasonsToJoin' => "Tools for <b>members</b>.\nClasses & people who build things."]);
        $this->scriptMembersEvent();
        $this->scriptPlans();

        $panel = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventPanel');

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
        $this->api->answer('GET', '/api/v1/plans', 503, A::refusal('unavailable', 'This is not available just now.'));

        $panel = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventPanel');

        $this->assertSeeInOrder($panel, [JoinSide::TITLE, JoinSide::BUTTON, 'I am a member']);
        $this->assertStringNotContainsString('data-testid="eventJoinPlans"', $panel);
    }

    public function test_an_event_for_members_answered_short_and_canceled_says_so_before_who_it_is_for(): void
    {
        $this->scriptMembersEvent(['canceledAt' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'), 'reason' => 'The room is flooded.']);
        $this->scriptPlans();

        $panel = self::part(self::assertPublicEventPage($this->get($this->path())), 'eventPanel');

        $this->assertStringContainsString('data-testid="eventPanelNotice">Canceled: The room is flooded. This is for members.</p>', $panel);
    }

    public function test_an_event_for_members_answered_short_to_a_person_signed_in_outside_its_audience_draws_the_sentence_and_the_plans_alone(): void
    {
        $this->signInAsMember();
        $this->scriptMembersEvent();
        $this->scriptPlans();

        $response = $this->get($this->path());
        self::assertPortalPage($response);
        $panel = self::part((string) $response->getContent(), 'eventPanel');

        $this->assertSeeInOrder($panel, ['Members night', 'When', 'This is for members.', JoinSide::TITLE, 'Sample monthly plan', '$50.00 a month', JoinSide::BUTTON]);
        $this->assertStringNotContainsString('<form', $panel);
        foreach (['I am a member', 'Password', 'mh-register__rule', 'eventRegisterNonmember'] as $absent) {
            $this->assertStringNotContainsString($absent, $panel, 'The left side alone: '.$absent);
        }
    }

    public function test_a_visitor_at_a_draft_or_private_event_is_refused_and_offered_sign_in(): void
    {
        foreach (['draftEvent', 'privateEvent'] as $word) {
            $this->eventId = A::id($word);
            $this->api->answer('GET', '/api/v1/events/'.$this->eventId, 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'events.event.view'));

            $response = $this->get($this->path());

            $html = self::assertPublicEventPage($response, 403);
            $response->assertSee('data-code="permissionMissing"', false)->assertSeeText('You can\'t do that, or it doesn\'t exist.');
            $this->assertStringContainsString('href="http://localhost/signIn?returnTo='.rawurlencode($this->path()).'"', $html, 'The sign-in comes back to the event.');
            $response->assertDontSee('data-mh-modal-body', false);
        }
    }

    public function test_a_member_at_an_event_they_may_not_view_reads_the_refusal_in_the_portal(): void
    {
        $this->signInAsMember();
        $this->eventId = A::id('draftEvent');
        $this->api->answer('GET', '/api/v1/events/'.$this->eventId, 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'events.event.view'));

        $response = $this->get($this->path());

        self::assertPortalPage($response, 403);
        $response->assertSee('data-code="permissionMissing"', false)->assertSeeText('You can\'t do that, or it doesn\'t exist.');
    }

    public function test_an_id_the_server_has_no_event_for_is_the_not_found_page(): void
    {
        $this->eventId = A::id('nobodysEvent');
        $this->api->answer('GET', '/api/v1/events/'.$this->eventId, 404, A::refusal('notFound', 'There is no such event.'));

        $response = $this->get($this->path());

        $response->assertNotFound();
        $response->assertDontSee('data-mh-modal-body', false);
        $response->assertDontSee('There is no such event.');
    }

    public function test_an_address_that_cannot_be_an_events_id_is_not_found_and_asks_the_api_nothing(): void
    {
        $this->get('/events/not-an-id')->assertNotFound();

        $this->assertSame([], array_values(array_filter($this->api->calls, static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/events'))));
    }

    public function test_a_refusal_that_is_neither_draws_the_servers_words(): void
    {
        $this->eventId = A::id('busyEvent');
        $this->api->answer('GET', '/api/v1/events/'.$this->eventId, 503, A::refusal('unavailable', 'The member system cannot answer now. Try again in a minute.'));

        $response = $this->get($this->path());

        self::assertPublicEventPage($response, 503);
        $response->assertSee('data-code="unavailable"', false);
        $response->assertSee('The member system cannot answer now. Try again in a minute.');
        $response->assertDontSee('data-mh-modal-body', false);
    }

    public function test_the_modal_is_given_the_same_page_and_the_home_entry_is_marked_on_it(): void
    {
        $this->scriptEvent();

        $plain = (string) $this->get($this->path())->assertOk()->getContent();
        $modal = (string) $this->get($this->path(), ['MH-Modal' => '1'])->assertOk()->getContent();

        $sameKeys = static fn (string $html): string => (string) preg_replace('#name="idempotencyKey" value="[0-9a-f]{32}"#', 'name="idempotencyKey" value=""', $html);
        $this->assertSame($sameKeys(self::part($plain, 'eventPanel')), $sameKeys((string) preg_replace('#name="_token" value="[^"]+"#', 'name="_token" value="'.self::tokenOf($plain).'"', self::part($modal, 'eventPanel'))));
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost"\s+aria-current="page"\s*>\s*<span class="nav-link-title">Home</span>#', $plain);
    }

    public function test_opened_by_its_address_the_page_draws_the_calendar_under_the_panel_and_each_line_opens_its_event_in_the_modal(): void
    {
        $this->scriptEvent();
        $other = A::id('otherEvent');
        $this->api->answer('GET', '/api/v1/eventCategories', 200, A::list([C::category('category', 'Sample category')]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([C::event('otherEvent', 'Another sample class', CarbonImmutable::now('UTC')->startOfDay()->addDays(3)->setTime(18, 0))]));

        $html = self::assertPublicEventPage($this->get($this->path()));

        $this->assertSeeInOrder($html, ['data-testid="eventPanel"', 'Sample class', 'Upcoming', 'Another sample class']);
        $this->assertMatchesRegularExpression('#<a class="mh-event"[^>]*href="http://localhost/events/'.$other.'" data-mh-target="'.ShowEvent::CALENDAR_NONMEMBER.'" data-mh-modal>#', $html, 'A line of the calendar is one link to its event, marked to open in the modal and to redraw the calendar and the panel\'s side and facts when it closes.');
        $this->assertCount(4, InPlace::parts($html, ShowEvent::CALENDAR_NONMEMBER), 'The page draws every part a line names.');
        $this->assertStringContainsString('href="http://localhost/?', $html, 'The calendar\'s links lead to the home, whose calendar it is.');
        $this->assertStringNotContainsString('href="http://localhost/events?', $html);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/events'), 'The calendar is read once.');
    }

    public function test_for_a_person_signed_in_a_line_of_the_calendar_under_the_panel_names_the_members_side_and_the_facts(): void
    {
        $this->signInAsMember();
        $this->scriptEvent();
        $this->api->answer('GET', '/api/v1/eventCategories', 200, A::list([C::category('category', 'Sample category')]));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([C::event('otherEvent', 'Another sample class', CarbonImmutable::now('UTC')->startOfDay()->addDays(3)->setTime(18, 0))]));

        $html = (string) $this->get($this->path(), InPlace::read(ShowEvent::CALENDAR_YOURS))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#href="http://localhost/events/'.A::id('otherEvent').'" data-mh-target="'.ShowEvent::CALENDAR_YOURS.'" data-mh-modal>#', $html);
        $this->assertArrayHasKey(ShowEvent::MARK, InPlace::parts($html, ShowEvent::CALENDAR_YOURS), 'The mark "You are registered" is redrawn with them, drawn empty where the person is not registered.');
        $this->assertCount(5, InPlace::parts($html, ShowEvent::CALENDAR_YOURS), 'Closing a modal opened from the calendar redraws the panel\'s side and facts with the calendar, so the panel never keeps a press already made.');
    }

    public function test_fetched_for_the_modal_the_page_reads_no_calendar(): void
    {
        $this->scriptEvent();

        $modal = (string) $this->get($this->path(), ['MH-Modal' => '1'])->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="eventPanel"', $modal);
        $this->assertStringNotContainsString('Upcoming', $modal);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/eventCategories'));
    }

    /**
     * Script readEvent's answer for the event, a class for everyone that people register for here, with
     * these fields in place of its own.
     *
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    private function scriptEvent(array $fields = []): void
    {
        $this->eventId = A::id('event');
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->answer('GET', '/api/v1/events/'.$this->eventId, 200, C::given([
            'id' => $this->eventId,
            'etag' => '"r2f18bab9c605557394ba5a31c6f580e0"',
            'title' => 'Sample class',
            'description' => "Three hours at the bench.\n\nBring closed shoes.",
            'type' => 'class',
            'course' => ['id' => A::id('course'), 'etag' => '"rabd89cca13daa1fe9d645a6102a7bca7"', 'name' => 'Sample course'],
            'categories' => [['id' => A::id('category'), 'etag' => '"r18bdf7b2ac4692446d3460d7555b362b"', 'name' => 'Sample category']],
            'audience' => 'everyone',
            'place' => ['type' => 'area', 'area' => ['id' => A::id('area'), 'etag' => '"r2333a69a7152af103834a4e005f9a5a5"', 'name' => 'Area one'], 'address' => null, 'words' => null],
            'meetings' => [self::meeting($starts, $starts->addHours(3))],
            'registration' => 'here',
            'seats' => ['limit' => 8, 'left' => 8, 'standing' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'pricingLevels' => PricingLevelAnswers::one(self::money(0), self::money(4000), null),
            'priceFor' => 'nonmember',
            'asks' => [],
            'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']],
            'agreementsAsked' => false,
            'whole' => true,
            'over' => false,
            'move' => null,
            'cancellation' => null,
            'terms' => ['cancelHoursBefore' => 24, 'refundPercentAfter' => 0, 'fullRefundUntil' => null, 'registrationClosesAt' => null], 'yours' => null,
            ...$fields,
        ]));
    }

    /**
     * Script readEvent to answer an event for members in its short form, as the server answers a caller
     * outside its audience: its id, title, who can come and meeting, its canceling where one is given, and
     * the words that say who it is for.
     *
     * @param  ?array{canceledAt: string, reason: string}  $cancellation  Its canceling; null for none.
     */
    private function scriptMembersEvent(?array $cancellation = null): void
    {
        $this->eventId = A::id('membersEvent');
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(18, 30);
        $this->api->answer('GET', '/api/v1/events/'.$this->eventId, 200, [
            'id' => $this->eventId,
            'etag' => '"r2f18bab9c605557394ba5a31c6f580e0"',
            'title' => 'Members night',
            'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'meetings' => [self::meeting($starts, $starts->addMinutes(150))],
            'whole' => false,
            ...($cancellation === null ? [] : ['cancellation' => $cancellation]),
            'forWhom' => 'This is for members.',
        ]);
    }

    /**
     * Script listPlans: two plans joined online, one that needs an admin's approval and one the public
     * cannot buy.
     */
    private function scriptPlans(): void
    {
        $plan = static fn (string $word, string $name, int $amount, string $term, array $fields = []): array => ['id' => A::id($word), 'etag' => '"re7ef7214c2083c039ef8874c8bc53da5"', 'name' => $name, 'price' => C::money($amount), 'term' => $term,
            'peopleCovered' => 1, 'gracePeriodSeconds' => 864000, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => [], ...$fields];
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([
            $plan('monthlyPlan', 'Sample monthly plan', 5000, 'monthly'),
            $plan('approvedPlan', 'Sample approved plan', 9000, 'monthly', ['needsApproval' => true]),
            $plan('deskPlan', 'Sample desk plan', 7000, 'monthly', ['publicCanBuy' => false]),
            $plan('yearlyPlan', 'Sample yearly plan', 50000, 'yearly'),
        ]));
    }

    /**
     * The event's page's path.
     */
    private function path(): string
    {
        return '/events/'.$this->eventId;
    }

    /**
     * A meeting as the API answers it.
     *
     * @param  CarbonImmutable  $starts  Its start, in UTC.
     * @param  CarbonImmutable  $ends  Its end, in UTC.
     * @return array<string, string>
     */
    private static function meeting(CarbonImmutable $starts, CarbonImmutable $ends): array
    {
        return ['id' => A::id('meeting'.$starts->format('U')), 'etag' => '"r4f395730fb2463767ab4a4a7cf79d8a4"', 'startsAt' => $starts->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $ends->format('Y-m-d\TH:i:s\Z'), 'day' => $starts->format('Y-m-d')];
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
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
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

    /**
     * The forgery token a page's forms carry.
     *
     * @param  string  $html  The page.
     */
    private static function tokenOf(string $html): string
    {
        if (preg_match('#name="_token" value="([^"]+)"#', $html, $token) !== 1) {
            self::fail('The page\'s forms carry the forgery token.');
        }

        return $token[1];
    }
}
