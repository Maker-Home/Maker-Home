<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Requests\Calendar\ListEventsRequest;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Events\Event;
use App\Models\Events\EventPicture;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventPictures;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationFacts;
use App\Support\Events\EventPlaceInput;
use App\Support\Permissions\RoleDefinition;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\Seams\SinglePurposeLinkTypes;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Database\Fixtures\RegistrationFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Files\LocalStorageInTest;

/**
 * Who reads what of an event (docs/design.md API-25, ADM-1, EVT-2, EVT-26, EVT-29, INS-3, R402): the one read
 * and the one list, each asked by every type of caller of every type of event, the clock stopped. A caller
 * who reads every event, by a role whose powers are live, by that person's personal token, narrowed or not
 * where it was given the events area, or by a key given the permission, reads every event whole, a draft and a private one included, with the facts that manage it,
 * how its instructors are paid where they also see that, and where it is posted on the read alone. Every other
 * caller, a link's token of such a person and a token narrowed to another area among them, is answered as the calendar answers: a draft and a
 * private event are refused and listed nowhere, an event for members is short outside its audience, and no
 * fact that manages an event, an online link included, is given. Without a state the list is the calendar's
 * for every caller; each state keeps exactly what it says, drafts and private events for a caller who reads
 * every event alone. The span may be open on either side, and lasts past 92 days only for a caller who reads
 * every event. The list is by the first meeting in it, those
 * with none last, then by id, across its cursor. A filter by area leaves a short event out. A page costs the
 * same for three events as for thirty. A signed-in caller's answers are not stored.
 *
 * Its tests of every caller against every event take seconds, so they are in the group slow, which the
 * default run leaves out and a landing runs: `mh test phpunit integration --group slow`.
 */
final class EventReadersTest extends EventsTestCase
{
    use LocalStorageInTest;

    /** The statements one page of the list costs a visitor, whatever the events on it number: what each event asks to be signed is read for the page at once. */
    private const int VISITOR_STATEMENTS = 23;

    /** The statements one page of the list costs a key that reads every event, likewise. */
    private const int KEY_STATEMENTS = 75;

    /** The statements one page costs a person who reads every event beyond what it costs a member, likewise: a difference of two sets that happen to be the same size. The holder alone reads what manages each event (its instructors, pay, access, seats taken, change requests, links and the end of its run, ten statements); the member alone reads their own standing (seven) and which events they or a child of theirs is registered for or teaches, for their links (three). */
    private const int HOLDER_OVER_MEMBER = 0;

    /** Every fact that manages an event, given to a caller who reads every event alone. */
    private const array MANAGED = ['state', 'private', 'onlineLink', 'lengthSeconds', 'recordedAt', 'createdAt', 'publishedAt', 'firstOfRunId', 'runEndsOn', 'recurrence', 'access', 'waitlistModeOwn', 'instructorsNotCertified', 'mayTakeAttendance', 'payArrangement', 'listings', 'taxClasses'];

    /** The facts a caller who reads every event is always given, each null where the event has none. */
    private const array ALWAYS = ['state', 'private', 'onlineLink', 'lengthSeconds', 'recordedAt', 'createdAt', 'publishedAt', 'firstOfRunId', 'runEndsOn', 'recurrence', 'access', 'waitlistModeOwn', 'instructorsNotCertified', 'mayTakeAttendance'];

    /** The callers who read every event. */
    private const array HOLDERS = ['holder', 'holderToken', 'narrowedWithEvents', 'keyViewAll', 'payHolder', 'moneyHolder', 'moneyNarrowed'];

    /** The callers who read every event by a role, and so may read every roster and are told whether they may take its attendance. */
    private const array ROSTER_READERS = ['holder', 'holderToken', 'narrowedWithEvents', 'payHolder', 'moneyHolder', 'moneyNarrowed'];

    /** The callers who read every event and are shown how its instructors are paid: by setting it, or by seeing money with a token given that area. */
    private const array PAY_READERS = ['payHolder', 'moneyHolder'];

    /** The callers who read every event and the tax table, with a token given the money area. */
    private const array TAX_READERS = ['moneyHolder'];

    /** The callers in the audience of an event for members who do not read every event. */
    private const array MEMBERS = ['member', 'registeredMember'];

    /** The events no caller but one who reads every event is given. */
    private const array HIDDEN = ['draft', 'private'];

    /** The events the calendar lists, as a list without a state does to every caller. */
    private const array CALENDAR = ['everyone', 'members', 'canceledComing', 'class'];

    /** The events that are published, canceled or not. */
    private const array PUBLISHED = ['everyone', 'members', 'canceledComing', 'canceledOver', 'class'];

    /** The callers, each asked of every event. */
    private const array CALLERS = ['nobody', 'member', 'registeredMember', 'nonMember', 'guardian', 'instructor', 'otherInstructor', 'holder', 'lapsedHolder', 'endedRole', 'lapsedNeed', 'holderToken', 'narrowedWithEvents', 'narrowedWithoutEvents', 'linkToken', 'payLink', 'keyViewAll', 'keyWithout', 'payHolder', 'moneyHolder', 'moneyNarrowed', 'moneyViewer'];

    #[Group('slow')]
    public function test_the_read_answers_each_caller_each_event_as_who_reads_what_says(): void
    {
        [$events, $callers] = $this->world();

        foreach (self::CALLERS as $who) {
            foreach ($events as $what => $event) {
                $response = $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $callers[$who]);
                $cell = "{$who} reads {$what}";
                if (! in_array($who, self::HOLDERS, true) && in_array($what, self::HIDDEN, true)) {
                    $response->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

                    continue;
                }
                $this->assertSame(200, $response->getStatusCode(), $cell.': '.$response->getContent());
                $answer = (array) $response->json();
                $this->assertCut($answer, $who, $what, $cell, true);
            }
        }
    }

    #[Group('slow')]
    public function test_the_list_holds_for_each_caller_what_they_may_read_and_without_a_state_the_calendar(): void
    {
        [$events, $callers] = $this->world();
        $ours = array_flip(array_map(static fn (Event $event): string => $event->public_id, $events));
        $span = $this->days(-1, 30);

        foreach (self::CALLERS as $who) {
            $holder = in_array($who, self::HOLDERS, true);
            $calendar = $this->listedOf($span, $callers[$who], $ours);
            $this->assertEqualsCanonicalizing(self::CALENDAR, array_keys($calendar), "{$who}: the calendar.");
            $every = $this->listedOf($span.'&state=draft,published,private,canceled', $callers[$who], $ours);
            $this->assertEqualsCanonicalizing($holder ? array_keys($events) : self::PUBLISHED, array_keys($every), "{$who}: every state.");
            foreach ($every as $what => $item) {
                $this->assertCut($item, $who, $what, "{$who} lists {$what}", false);
            }
        }
    }

    #[Group('slow')]
    public function test_each_state_keeps_exactly_what_it_says_and_a_draft_or_a_private_event_only_for_a_caller_who_reads_every_event(): void
    {
        [$events, $callers] = $this->world();
        $ours = array_flip(array_map(static fn (Event $event): string => $event->public_id, $events));
        $span = $this->days(-1, 30);
        $states = [
            'draft' => ['draft'],
            'published' => ['everyone', 'members', 'class'],
            'private' => ['private'],
            'canceled' => ['canceledComing', 'canceledOver'],
            'draft,private' => ['draft', 'private'],
            'published,canceled' => self::PUBLISHED,
        ];

        foreach ($states as $state => $kept) {
            foreach (['holder', 'keyViewAll', 'member', 'nobody', 'linkToken'] as $who) {
                $expected = in_array($who, self::HOLDERS, true) ? $kept : array_values(array_diff($kept, self::HIDDEN));
                $this->assertEqualsCanonicalizing($expected, array_keys($this->listedOf($span.'&state='.$state, $callers[$who], $ours)), "{$who}: state {$state}.");
            }
        }
        $this->callOperation('GET', '/api/v1/events?'.$span.'&state=draft,over', headers: $callers['holder'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['state']]]);
    }

    public function test_the_span_may_be_open_on_either_side_and_the_list_is_by_the_first_meeting_in_it_then_those_with_none_then_by_id_across_its_cursor(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $place = EventFixture::area($area);
        $later = $this->events->event('Later', [$category], $place, $this->at(6), ['registration' => EventRegistration::None], meetings: 2, publish: false);
        $sooner = $this->events->event('Sooner', [$category], $place, $this->at(2), ['registration' => EventRegistration::None], publish: false);
        $unplaced = $this->events->event('Unplaced', [$category], $place, $this->at(1), ['registration' => EventRegistration::None], meetings: 0, publish: false);
        $alsoUnplaced = $this->events->event('Also unplaced', [$category], $place, $this->at(1), ['registration' => EventRegistration::None], meetings: 0, publish: false);
        [, $holder] = $this->admin();
        $ids = static fn (Event ...$events): array => array_map(static fn (Event $event): string => $event->public_id, $events);
        // An event with no meeting names no area yet (EVT-25), so the list is narrowed by its category.
        $query = 'state=draft&categoryId='.$category->id;

        $this->assertSame($ids($sooner, $later, $unplaced, $alsoUnplaced), $this->walked($query, $holder, 1), 'With no span, by the first meeting, those with none last, then by id.');
        $this->assertSame($ids($later), $this->walked($query.'&from='.$this->at(3)->format('Y-m-d'), $holder, 1), 'From alone, by the first meeting from then.');
        $this->assertSame($ids($sooner, $later), $this->walked($query.'&until='.$this->at(20)->format('Y-m-d'), $holder, 1), 'Until alone.');
        $this->assertSame($ids($later), $this->walked($query.'&from='.$this->at(10)->format('Y-m-d').'&until='.$this->at(20)->format('Y-m-d'), $holder, 1), 'A later meeting places an event in a span its first is before.');
        $today = CarbonImmutable::now()->utc();
        $this->callOperation('GET', '/api/v1/events?datePreset=thisMonth&from='.$today->format('Y-m-d'), headers: $holder)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['datePreset']]]);
    }

    public function test_a_caller_who_reads_every_event_lists_a_span_or_a_preset_of_a_year_and_any_other_caller_is_held_to_92_days(): void
    {
        $category = $this->ground->category();
        $late = $this->events->event('Late in the year', [$category], EventFixture::area($this->ground->area()), $this->at(300), ['registration' => EventRegistration::None]);
        [, $holder] = $this->admin();
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $span = $this->days(0, 365).'&categoryId='.$category->id;

        foreach (['a holder' => $holder, 'a key given the permission' => $this->key([Permission::EventsEventView, Permission::EventsEventPublisherView])] as $who => $caller) {
            $this->assertSame([$late->public_id], $this->listed($span, $caller), $who.' lists a span of a year.');
        }
        foreach (['nobody' => [], 'a member' => $member, 'a key without the permission' => $this->key([Permission::EventsCourseView])] as $who => $caller) {
            $this->callOperation('GET', '/api/v1/events?'.$span, headers: $caller)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['until']]]);
        }
        $this->callOperation('GET', '/api/v1/events?from='.$this->at(2)->format('Y-m-d').'&until='.$this->at(1)->format('Y-m-d'), headers: $holder)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['until']]]);
        $this->callOperation('GET', '/api/v1/events?datePreset=thisYear', headers: $holder)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/events?datePreset=thisYear', headers: $member)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields.datePreset', 'Choose a range of '.(ListEventsRequest::MOST_DAYS + 1).' days or fewer.');
    }

    public function test_a_filter_by_area_leaves_an_event_answered_short_out_and_keeps_it_for_who_reads_it_whole(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $social = $this->events->membersSocial($area, $category, $this->at(3));
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $holder] = $this->admin();
        $span = $this->days(-1, 30);

        $this->assertContains($social->public_id, $this->listed($span), 'Unfiltered, a visitor is listed it short.');
        $this->assertNotContains($social->public_id, $this->listed($span.'&areaId='.$area->id), 'By area, a visitor is not.');
        $this->assertSame([$social->public_id], $this->listed($span.'&areaId='.$area->id, $member));
        $this->assertSame([$social->public_id], $this->listed($span.'&areaId='.$area->id, $holder));
    }

    public function test_a_page_costs_the_same_for_three_events_as_for_thirty_for_a_visitor_and_a_caller_who_reads_every_event(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $holder] = $this->admin();
        $key = $this->key([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $made = 0;
        // Each at an hour of its own, so none holds the area when another does.
        $make = function (int $count) use ($area, $category, &$made): void {
            for ($end = $made + $count; $made < $end; $made++) {
                $this->events->event('Open night '.$made, [$category], EventFixture::area($area), $this->at(1 + $made % 20, 8 + intdiv($made, 20) * 4), ['registration' => EventRegistration::None], minutes: 60);
            }
        };
        $query = $this->days(-1, 30).'&categoryId='.$category->id;
        $callers = [[], $key, $member, $holder];
        $costs = function (int $size) use ($query, $callers): array {
            [$visitor, $key, $member, $holder] = array_map(fn (array $caller): int => $this->statementsOf(fn (): TestResponse => $this->page($query, $caller, $size)), $callers);

            // What a person is told of each event, as registering would answer them, is the registrations
            // part's forecast; what reading every event adds to it is the difference.
            return [$visitor, $key, $holder - $member];
        };
        $make(3);
        foreach ($callers as $caller) {
            $this->page($query, $caller, 3);
        }
        $few = $costs(3);
        $make(27);
        $many = $costs(30);

        $this->assertSame([self::VISITOR_STATEMENTS, self::KEY_STATEMENTS, self::HOLDER_OVER_MEMBER], $few, 'Three events.');
        $this->assertSame([self::VISITOR_STATEMENTS, self::KEY_STATEMENTS, self::HOLDER_OVER_MEMBER], $many, 'Thirty events.');
    }

    public function test_a_role_that_reads_every_event_is_stamped_used_where_it_gave_what_no_other_caller_is_given(): void
    {
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $draft = $this->events->event('Draft', [$category], EventFixture::area($area), $this->at(2), ['registration' => EventRegistration::None], publish: false);
        $private = $this->events->privateBooking($area, $category, $this->at(4));
        $open = $this->events->event('Open night', [$category], EventFixture::area($area), $this->at(3), ['registration' => EventRegistration::None]);
        $picture = $this->picture($draft);
        $stamped = function (string $what, string $uri, bool $stamps): void {
            [$person, $headers] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
            $grant = (int) $this->stored(RoleGrant::class)->where('person_id', $person->id)->value('id');
            $this->assertFalse(DB::table('role_grant_uses')->where('role_grant_id', $grant)->exists(), $what.': not used before.');

            $answer = $this->callOperation('GET', $uri, headers: $headers)->assertStatus(200);

            $this->assertSame($stamps, DB::table('role_grant_uses')->where('role_grant_id', $grant)->exists(), $what.($stamps ? ' stamps the role used.' : ' stamps nothing.'));
            if (str_contains($uri, '/pictures/')) {
                return;
            }
            $first = $answer->json('items.0') ?? $answer->json();
            $this->assertIsArray($first);
            $this->assertArrayHasKey('state', $first, $what.': the answer carries the facts that manage the event.');
        };

        $stamped('reading a draft', '/api/v1/events/'.$draft->public_id, true);
        $stamped('listing a state that brings a draft', '/api/v1/events?state=draft&categoryId='.$category->id, true);
        $stamped('reading a private event', '/api/v1/events/'.$private->public_id, true);
        $stamped('fetching a draft\'s picture', '/api/v1/events/'.$draft->public_id.'/pictures/'.$picture->public_id, true);
        $stamped('reading a published event for everyone', '/api/v1/events/'.$open->public_id, false);
        $stamped('a page of the calendar with no draft and no private event', '/api/v1/events?'.$this->days(-1, 30).'&categoryId='.$category->id, false);
    }

    public function test_a_signed_in_callers_answers_are_not_stored_along_the_way(): void
    {
        $event = $this->events->event('Open night', [$this->ground->category()], EventFixture::area($this->ground->area()), $this->at(2), ['registration' => EventRegistration::None], publish: false);
        [, $holder] = $this->admin();
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());

        foreach ([[$holder, '/api/v1/events/'.$event->public_id], [$holder, '/api/v1/events?state=draft'], [$member, '/api/v1/events?'.$this->days(-1, 30)]] as [$caller, $uri]) {
            $response = $this->callOperation('GET', $uri, headers: $caller)->assertStatus(200);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $uri);
        }
    }

    /**
     * One event of each type, and a caller of each type, the clock stopped once the canceled event that is
     * over has ended.
     *
     * @return array{0: array<string, Event>, 1: array<string, array<string, string>>} The events and the callers by name.
     */
    private function world(): array
    {
        // Every caller reads from one address, many times a minute.
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 10000);
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 1000);
        $area = $this->ground->area();
        $category = $this->ground->category();
        $place = EventFixture::area($area);
        $none = ['registration' => EventRegistration::None];
        $teacher = $this->people->withSignIn();
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $events = [
            // Free, and registered for here, so a member can be registered for it.
            'everyone' => $this->events->event('Online meetup', [$category], new EventPlaceInput(EventPlaceType::Online, onlineLink: 'https://meet.example.org/meetup'), $this->at(2), ['registration' => EventRegistration::Here, 'seats' => 20, 'prices.member' => $this->money(0), 'prices.nonmember' => $this->money(0), 'agreementsAsked' => false]),
            'members' => $this->events->membersSocial($area, $category, $this->at(3)),
            'draft' => $this->events->event('Draft', [$category], $place, $this->at(4), $none, publish: false),
            'private' => $this->events->privateBooking($area, $category, $this->at(5)),
            'canceledComing' => $this->events->event('Canceled, coming', [$category], $place, $this->at(6), $none),
            'canceledOver' => $this->events->event('Canceled, over', [$category], $place, $this->at(0, 13), $none, minutes: 60),
            'class' => $this->events->event('Class', [$category], EventFixture::area($this->ground->area()), $this->at(7), ['courseId' => $course->id], instructors: [$teacher]),
        ];
        [, $admin] = $this->admin();
        foreach (['canceledComing', 'canceledOver'] as $canceled) {
            $this->callOperationFromRead('POST', '/api/v1/events/'.$events[$canceled]->public_id.'/cancel', ['reason' => 'The room is closed.'], $admin)->assertStatus(200);
        }
        [, $treasurer] = $this->signedIn([Permission::MoneyPayArrangementDelete, Permission::MoneyPayArrangementEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $money = $this->money(5000);
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$events['class']->public_id.'/payArrangement', ['type' => 'flat', 'amount' => ['amount' => $money->amount, 'currency' => $money->currency], 'per' => 'class'], $treasurer)->assertStatus(200);
        // A role that reads every event, held until moments before the clock moves on, and a role that needs a
        // certification its holder let lapse days ago: neither counts by the time the callers call.
        $ended = $this->people->withSignIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($ended, $this->role([]), $this->at(0, 14), ActedBy::system()));
        $this->assertTrue($this->readsEveryEvent($ended), 'Until it ends, the role reads every event.');
        $lapsedNeed = $this->lapsedNeed();
        // The canceled event that is over has ended; everything after is made at this moment.
        $this->travelTo($this->at(0, 16));
        $this->assertFalse($this->readsEveryEvent($ended), 'Ended, it does not.');

        [$holderPerson, $holder] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventRosterView]);
        $lapsed = $this->callers->signedIn(null, null, false);
        $this->give($lapsed['person'], [Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventRosterView]);
        [$moneyPerson, $moneyHolder] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventRosterView, Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::MoneyTaxTableView]);
        $memberPerson = $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->firstOrFail();
        $this->app->make(RegistrationFixture::class)->registered($events['everyone'], $memberPerson);
        $otherTeacher = $this->people->withSignIn();
        $this->events->event('Another class', [$category], EventFixture::area($this->ground->area()), $this->at(9), ['courseId' => $course->id], instructors: [$otherTeacher]);
        [$linkToken, $payLink] = $this->linkTokens($holderPerson, $this->people->withSignIn());
        $callers = [
            'nobody' => [],
            'member' => $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding())[1],
            'registeredMember' => $this->callers->signedIn($memberPerson)['headers'],
            'nonMember' => $this->signedIn()[1],
            'guardian' => $this->callers->signedIn($this->people->guardianAndMinor()['guardian'])['headers'],
            'instructor' => $this->callers->signedIn($teacher)['headers'],
            'otherInstructor' => $this->callers->signedIn($otherTeacher)['headers'],
            'holder' => $holder,
            'lapsedHolder' => $lapsed['headers'],
            'endedRole' => $this->callers->signedIn($ended)['headers'],
            'lapsedNeed' => $this->callers->signedIn($lapsedNeed)['headers'],
            'holderToken' => $this->signedInWithPersonalToken(person: $holderPerson)[1],
            // A personal token its person narrowed reaches every event only where it was given the events area.
            'narrowedWithEvents' => $this->callers->withPersonalToken($holderPerson, [TokenScope::EventsRead, TokenScope::RolePowers])['headers'],
            'narrowedWithoutEvents' => $this->callers->withPersonalToken($holderPerson, [TokenScope::MembersRead, TokenScope::RolePowers])['headers'],
            'linkToken' => $linkToken,
            'payLink' => $payLink,
            'keyViewAll' => $this->key([Permission::EventsEventView, Permission::EventsEventPublisherView]),
            'keyWithout' => $this->key([Permission::EventsCourseView]),
            'payHolder' => $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventRosterView, Permission::MoneyPayArrangementDelete, Permission::MoneyPayArrangementEdit])[1],
            'moneyHolder' => $moneyHolder,
            // Its person sees money too, but it was given the events area alone, so it is shown nothing that only money shows.
            'moneyNarrowed' => $this->callers->withPersonalToken($moneyPerson, [TokenScope::EventsRead, TokenScope::RolePowers])['headers'],
            // Seeing money and not reading every event gives nothing of an event that only money shows.
            'moneyViewer' => $this->signedIn([Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView])[1],
        ];

        return [$events, $callers];
    }

    /**
     * Hold one event's answer to what its caller is given: whole or short, and exactly the facts that manage
     * it that the caller may be given.
     *
     * @param  array<array-key, mixed>  $answer  The event as answered.
     * @param  string  $who  The caller.
     * @param  string  $what  The event.
     * @param  string  $cell  What the cell is, for a failure.
     * @param  bool  $read  Whether it was read by its id, and not listed.
     */
    private function assertCut(array $answer, string $who, string $what, string $cell, bool $read): void
    {
        $holder = in_array($who, self::HOLDERS, true);
        $whole = $what !== 'members' || $holder || in_array($who, self::MEMBERS, true);
        $this->assertSame($whole, $answer['whole'] ?? null, $cell.': whole.');
        $given = array_values(array_intersect(self::MANAGED, array_keys($answer)));
        if (! $holder) {
            $this->assertSame([], $given, $cell.': no fact that manages it.');

            return;
        }
        $expected = [...self::ALWAYS];
        if (in_array($who, self::PAY_READERS, true)) {
            $expected[] = 'payArrangement';
            $this->assertSame($what === 'class' ? 'flat' : null, $answer['payArrangement']['type'] ?? null, $cell);
        }
        // A class's lines are its course's to set apart, so it carries none of its own.
        if (in_array($who, self::TAX_READERS, true) && $what !== 'class') {
            $expected[] = 'taxClasses';
            $this->assertSame([], $answer['taxClasses'], $cell);
        }
        if ($read) {
            $expected[] = 'listings';
        }
        $this->assertEqualsCanonicalizing($expected, $given, $cell.': the facts that manage it.');
        $this->assertSame($what === 'private', $answer['private'], $cell);
        $this->assertSame($what === 'everyone' ? 'https://meet.example.org/meetup' : null, $answer['onlineLink'], $cell.': null where there is none.');
        $this->assertSame(in_array($what, self::PUBLISHED, true), $answer['publishedAt'] !== null, $cell);
        $this->assertSame(in_array($who, self::ROSTER_READERS, true), is_bool($answer['mayTakeAttendance']), $cell.': null for a caller who may not read its roster.');
    }

    /**
     * Give an event a picture, as the events part sets it.
     *
     * @param  Event  $event  The event.
     */
    private function picture(Event $event): EventPicture
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $file = new \SplTempFileObject;
        $file->fwrite("\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', 2, 2, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", 2), 2))).$chunk('IEND', ''));
        $file->rewind();
        $set = $this->app->make(EventPictures::class)->set($event, $file);
        $this->assertIsArray($set);
        $this->assertInstanceOf(EventPicture::class, $set[0]);

        return $set[0];
    }

    /**
     * The query of a span of days around today.
     *
     * @param  int  $from  The first day, in days from today.
     * @param  int  $until  The last day, in days from today.
     */
    private function days(int $from, int $until): string
    {
        $today = CarbonImmutable::now()->utc();

        return 'from='.$today->addDays($from)->format('Y-m-d').'&until='.$today->addDays($until)->format('Y-m-d');
    }

    /**
     * This test's events a list answers a caller, every page followed, each by its name.
     *
     * @param  string  $query  The query, without a cursor.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  array<string, string>  $ours  This test's events' names, by their ids.
     * @return array<string, array<array-key, mixed>>
     */
    private function listedOf(string $query, array $headers, array $ours): array
    {
        $byName = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/events?'.$query.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers);
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            foreach ((array) $response->json('items') as $item) {
                $this->assertIsArray($item);
                $this->assertArrayNotHasKey('listings', $item, 'A row of the list carries no place where it is posted.');
                if (isset($ours[(string) $item['id']])) {
                    $byName[$ours[(string) $item['id']]] = $item;
                }
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        return $byName;
    }

    /**
     * The ids a list answers a caller, a page of a size at a time, every page followed.
     *
     * @param  string  $query  The query, without a cursor or a size.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  int  $limit  The size of a page.
     * @return list<string>
     */
    private function walked(string $query, array $headers, int $limit): array
    {
        $ids = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/events?'.$query.'&limit='.$limit.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $ids[] = (string) $item['id'];
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }

    /**
     * One page of the list, of a size, which holds as many events.
     *
     * @param  string  $query  The query.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  int  $limit  The size of the page.
     * @return TestResponse<Response>
     */
    private function page(string $query, array $headers, int $limit): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events?'.$query.'&limit='.$limit, headers: $headers)->assertStatus(200)->assertJsonCount($limit, 'items');
    }

    /**
     * A role of this test's own that reads every event, and needs some certifications.
     *
     * @param  list<string>  $needs  The public ids of the certifications it needs.
     */
    private function role(array $needs): Role
    {
        $role = $this->app->make(RoleService::class)->createAs(new RoleDefinition('Role '.$this->ids->next()->value, [Permission::EventsEventView]), ActedBy::system(), $needs);
        $this->assertInstanceOf(Role::class, $role);

        return $role;
    }

    /**
     * A person who holds a role that reads every event and needs a certification, which they were granted
     * days ago for one day and let lapse, so the role does not count now.
     */
    private function lapsedNeed(): Person
    {
        $person = $this->people->withSignIn();
        $certification = $this->app->make(Certifications::class)->create(new CertificationFacts('Certification '.$this->ids->next()->value, '', null, 1, 0, 0, [RenewalMethod::Grant], null, null, true));
        $now = CarbonImmutable::now();
        $this->travelTo($now->subDays(5));
        $holding = DB::transaction(fn (): CertificationHolding|Refusal => $this->app->make(CertificationHoldings::class)->grant($person, (new Certification)->newQuery()->whereKey($certification->id)->lockForUpdate()->firstOrFail(), GrantMethod::Hand, ActedBy::system(), null));
        $this->assertInstanceOf(CertificationHolding::class, $holding);
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $this->role([$certification->public_id]), null, ActedBy::system()));
        $this->assertTrue($this->readsEveryEvent($person), 'While the certification counts, the role reads every event.');
        $this->travelTo($now);
        $this->assertFalse($this->readsEveryEvent($person), 'Lapsed, it does not.');

        return $person;
    }

    /**
     * Whether a person signed in now reads every event, as the events part asks it.
     *
     * @param  Person  $person  The person.
     */
    private function readsEveryEvent(Person $person): bool
    {
        return $this->app->make(EventAudiences::class)->readsEveryEvent($this->callers->caller($person));
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);
        $made = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * The headers of single-purpose links' tokens to pay what is overdue, one for each person given: a link's
     * subject stands in for the person, as the recovery part's own case would.
     *
     * @param  Person  ...$people  The people the links name.
     * @return list<array<string, string>> In the order given.
     */
    private function linkTokens(Person ...$people): array
    {
        $this->app->instance(LinkSubjects::class, new LinkSubjects);
        $this->app->instance(SinglePurposeLinkTypes::class, new SinglePurposeLinkTypes);
        $this->app->forgetInstance(SinglePurposeLinkService::class);
        $this->app->forgetInstance(SinglePurposeLinks::class);
        $named = [];
        foreach ($people as $person) {
            $named[$person->public_id] = $person;
        }
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::RecoveryCase, static fn (string $id): ?LinkSubject => isset($named[$id]) ? new LinkSubject($named[$id], $named[$id]) : null);
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::PayOverdue, static fn (string $id): bool => true);
        $headers = [];
        foreach ($people as $person) {
            $secret = $this->app->make(SinglePurposeLinks::class)->issue(SinglePurposeLinkType::PayOverdue, $person->public_id);
            $this->assertIsString($secret);
            $headers[] = ['Authorization' => 'Bearer '.$this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201)->json('token')];
        }

        return $headers;
    }

    /**
     * How many statements some work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
