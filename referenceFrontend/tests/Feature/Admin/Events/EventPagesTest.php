<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\ShowEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The list of events and an event's page (docs/design.md ADM-1, W-39, W-54, EVT-8, EVT-15): what each
 * asks the API, what it shows of the answer, and what it offers for each state the server answers; and
 * every admin page of an event asks for the role that reads every event before it reads anything.
 */
final class EventPagesTest extends EventsScreenTestCase
{
    public function test_the_list_shows_every_event_with_its_state_and_offers_new_event_and_book_an_area_to_who_may_manage(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('GET', '/api/v1/events', 200, A::list([
            self::managed(),
            self::managed(['state' => 'private', 'runEndsOn' => substr(self::at('+60 days'), 0, 10)], ['id' => 'PrivatePrivatePrivate01', 'title' => 'Held for a meeting', 'type' => 'generalEvent', 'course' => null, 'audience' => 'members', 'registration' => 'none']),
        ], 'nextOne'));
        $this->api->respond('GET', '/api/v1/eventCategories', 200, A::list([['id' => self::CATEGORY, 'etag' => '"rf9954dcc33c12e515a06ccf3e19bbded"', 'name' => 'Sample category', 'comingEventCount' => 0]]));

        $page = $this->get('/admin/events');

        self::assertAdminPage($page);
        $page->assertSee('Safety class one')->assertSee('A class of Sample course')->assertSee('Draft')->assertSee('Area one');
        $page->assertSee('Held for a meeting')->assertSee('Private: only admins see it')->assertSee('Not needed: just show up')->assertDontSee('How a person comes')->assertDontSee('People just come');
        $page->assertSee('Its run ends on '.(new \DateTimeImmutable(substr(self::at('+60 days'), 0, 10)))->format('l j F Y'));
        $page->assertSee(self::shown(self::at('+2 days')));
        $page->assertSee('href="http://localhost/admin/events/new" data-testid="newEvent"', false);
        $page->assertSee('href="http://localhost/admin/events/new?hold=1" data-testid="bookArea"', false);
        $page->assertDontSee('href="http://localhost/admin/events/new" data-mh-modal', false);
        $page->assertSee('href="http://localhost/admin/events?cursor=nextOne"', false);
        self::assertMenuOffers($page, 'Events/Classes');
    }

    public function test_an_empty_list_says_what_to_do(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('GET', '/api/v1/events', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/eventCategories', 200, A::list([]));

        $this->get('/admin/events')->assertOk()->assertSee('No event yet.')->assertSee('data-testid="noEvents"', false);
    }

    public function test_a_person_who_may_only_view_sees_the_list_and_an_event_with_each_action_disabled(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->api->respond('GET', '/api/v1/events', 200, A::list([self::managed()]));
        $this->api->respond('GET', '/api/v1/eventCategories', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $list = $this->get('/admin/events')->assertOk();
        $page = $this->get('/admin/events/'.self::EVENT);

        self::assertAdminPage($page);
        $list->assertDontSee('/admin/events/new', false);
        self::assertControlDisabled($list, 'newEvent');
        self::assertControlDisabled($list, 'bookArea');
        foreach (['/meetings', '?from=', '/edit', 'action="http://localhost/admin/events/'.self::EVENT.'/'] as $action) {
            $page->assertDontSee($action, false);
        }
        foreach (['publishBox', 'save', 'duplicateEvent', 'cancelBox'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $page->assertSee('Safety class one')->assertSee('data-testid="state">Draft', false);
        $page->assertSee('<fieldset disabled data-testid="eventOwnFields">', false)->assertSee('data-testid="eventNoPermission"', false);
    }

    public function test_the_list_and_an_event_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        foreach ([[self::managed()], []] as $events) {
            $this->assertControlsDisabledNotLeftOut('/admin/events', [PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView], function () use ($events): void {
                $this->api->respond('GET', '/api/v1/events', 200, A::list($events));
                $this->api->fallback('GET', '/api/v1/eventCategories', 200, A::list([]));
                $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));
                $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
            });
        }
        foreach ([self::managed(), self::managed([], ['meetings' => []])] as $event) {
            $this->assertControlsDisabledNotLeftOut('/admin/events/'.self::EVENT, [PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView], function () use ($event): void {
                $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $event);
                $this->scriptChoices();
                $this->api->fallback('GET', '/api/v1/courses/'.self::COURSE.'/instructors', 200, A::list([['etag' => '"r60767608d1518e52b58a9eb4ef381d2d"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
                $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/registrations', 200, A::list([]));
                $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/purchases', 200, A::list([]));
                $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/waitlistEntries', 200, A::list([]));
            });
        }
    }

    public function test_a_draft_is_its_form_and_offers_publish_duplicate_and_cancel_in_more(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $page = $this->get('/admin/events/'.self::EVENT);

        self::assertAdminPage($page);
        $page->assertSee('data-testid="publishBox"', false)->assertSee('data-testid="cancelBox"', false);
        $page->assertDontSee('data-testid="editEvent"', false)->assertDontSee('>Edit</a>', false)->assertDontSee('data-testid="giveTime"', false);
        $page->assertSeeInOrder(['data-testid="more"', 'data-testid="publishBox"', 'data-testid="duplicateEvent"', 'data-testid="cancelBox"'], false);
        $page->assertSee('href="http://localhost/admin/events/new?from='.self::EVENT.'"', false);
        $page->assertSeeInOrder(['id="eventDetailsSection"', 'id="eventDateSection"', 'id="eventAttendSection"', 'id="eventRegistrationSection"', 'id="eventLinksSection"', '</form>', 'id="eventPeopleSection"'], false);
        $page->assertSee('$20.00')->assertSee('$35.00')->assertSee('6 left of 6')->assertSee('You sign the liability waiver.');
        $page->assertSee('A first line.');
        $page->assertSee('value="'.self::typed(self::at('+2 days')).'"', false)->assertSee('value="'.self::typed(self::at('+2 days +2 hours')).'"', false);
    }

    public function test_the_at_a_glance_column_leads_with_the_status_and_first_meeting_and_sums_up_the_event_each_line_a_link_to_its_tab(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([
            'state' => 'published', 'private' => true, 'instructorsNotCertified' => ['Avery Example'],
            'access' => ['areas' => [['id' => A::id('wood'), 'etag' => '"r11f6443dd60a5f9d39b4101c1013c907"', 'name' => 'Wood shop']], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 0, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []],
            'listings' => [['publisher' => ['id' => A::id('board'), 'etag' => '"rb36997a1d236dcfbb4361d66a41384ec"', 'name' => 'Sample board'], 'posted' => true, 'status' => 'posted', 'due' => null, 'url' => null, 'postedAt' => null, 'postedByIntegrationKey' => null, 'failure' => null, 'prepared' => null]],
        ], [
            'registeredCount' => 4, 'registeredGuestCount' => 1, 'seats' => ['limit' => 6, 'left' => 2, 'status' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'instructors' => [['id' => A::id('avery'), 'etag' => '"rc5312c879eaa508e533084fd7dc0ab1d"', 'name' => 'Avery Example', 'photoUrl' => null]],
            'agreements' => [['documentId' => A::id('rules'), 'versionNumber' => 1, 'title' => 'Shop rules']],
        ]));

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $starts = (new \DateTimeImmutable(self::at('+2 days')))->setTimezone(new \DateTimeZone(self::ZONE));
        $ends = (new \DateTimeImmutable(self::at('+2 days +2 hours')))->setTimezone(new \DateTimeZone(self::ZONE));
        $times = $starts->format('a') === $ends->format('a') ? $starts->format('g:i').' to '.$ends->format('g:i a') : $starts->format('g:i a').' to '.$ends->format('g:i a');
        $this->assertStringContainsString('data-testid="recordAsideLead"', $html, 'The cards stand in the lead, above the tabs on a phone.');
        $lead = InPlace::part($html, 'eventGlance');
        $this->assertMatchesRegularExpression('#data-testid="glanceStatus">Published</span>\s*<span class="badge[^"]*" data-testid="glancePrivate">Private</span>#', $lead);
        $day = $starts->format($starts->format('Y') === (new \DateTimeImmutable('now', new \DateTimeZone(self::ZONE)))->format('Y') ? 'D j M' : 'D j M Y');
        $this->assertStringContainsString('data-testid="glanceFigure">'.$day.', '.$times.'</p>', $lead, 'The day leaves out its year within this year.');
        $this->assertStringContainsString('data-testid="glanceUnder">Area one · <a href="http://localhost/admin/courses/'.self::COURSE.'" data-testid="glanceCourse">Sample course</a></p>', $lead);
        $summary = InPlace::part($html, 'eventGlanceSummary');
        preg_match_all('#<dt>([^<]+)</dt>#', $summary, $terms);
        $this->assertSame(['Seats', 'Guests', 'Instructors', 'Price', 'Registration closes', 'Full refund until', 'Cancellation fee after deadline', 'Attendance', 'Posted', 'Agreements asked'], $terms[1], 'Waitlist is left out for a caller who may not read the waiting list.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT.'/waitlistEntries'), 'Nothing is read for it.');
        foreach ([
            'glanceSeats' => ['#eventRegistrationSection', '4 of 6 taken'], 'glancePrice' => ['#eventRegistrationSection', '$35.00'],
            'glanceGuests' => ['#eventPeopleSection', '1'], 'glanceInstructors' => ['#eventPeopleSection', '1'], 'glanceAttendance' => ['#eventPeopleSection', 'Not taken'],
            'glancePosted' => ['#eventLinksSection', '1 place'], 'glanceAgreements' => ['#eventAttendSection', 'Shop rules'],
        ] as $testid => [$tab, $words]) {
            $this->assertStringContainsString('data-testid="'.$testid.'"><a href="'.$tab.'">'.$words.'</a>', $summary, $testid.' links to its tab.');
        }
        $this->assertStringContainsString('data-testid="glanceNotCertified">1 not certified</span>', $summary);
        $this->assertStringContainsString('Wood shop</a>, from 15 min before to the end of each meeting', InPlace::part($html, 'eventGlanceAccess'));
    }

    public function test_a_published_event_is_saved_or_canceled_and_never_published_again(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 hour')], [
            'move' => ['movedAt' => self::at('-10 minutes'), 'reason' => 'The room was needed.'],
        ]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertDontSee('data-testid="publishBox"', false)->assertSee('data-testid="save"', false)->assertDontSee('>Move</a>', false)->assertSee('data-testid="cancelBox"', false);
        $page->assertSee('Moved after it was published')->assertSee('The room was needed.')->assertSee('data-testid="moveReason"', false)->assertSee('data-testid="courseFixed"', false);
        $page->assertDontSee('name="private"', false);
    }

    public function test_a_private_event_is_never_offered_publishing(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'private'], ['audience' => 'members', 'registration' => 'none']));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertDontSee('data-testid="publishBox"', false)->assertSee('data-testid="save"', false)->assertSee('data-testid="cancelBox"', false);
        $page->assertSee('data-testid="private">Private', false)->assertSee('value="none" checked', false)->assertDontSee('How a person comes');
    }

    public function test_a_canceled_event_shows_why_and_offers_nothing(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'canceled'], [
            'cancellation' => ['canceledAt' => self::at('-5 minutes'), 'reason' => 'The instructor is ill.'],
        ]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSee('data-testid="canceled"', false)->assertSee('The instructor is ill.')->assertSee(self::shown(self::at('-5 minutes')));
        foreach (['publishBox', 'cancelBox', 'duplicateEvent', 'more'] as $box) {
            $page->assertDontSee('data-testid="'.$box.'"', false);
        }
        foreach (['/meetings', '/edit', '?from='] as $url) {
            $page->assertDontSee($url, false);
        }
        $page->assertSee('<fieldset class="mh-record__fields" data-testid="eventFields">', false);
        foreach (['eventOwnFields', 'eventWhoFields', 'eventPriceFields', 'eventOwnFieldsAfter'] as $group) {
            $page->assertSee('<fieldset disabled data-testid="'.$group.'">', false);
        }
        InPlace::assertDisabledIn((string) $page->getContent(), 'save', ShowEvent::CANCELED);
    }

    public function test_an_event_whose_last_meeting_ended_is_not_moved_published_or_canceled(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([], ['over' => true]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSee('Its last meeting has ended.')->assertDontSee('data-testid="publishBox"', false)->assertDontSee('data-testid="cancelBox"', false)->assertDontSee('/meetings', false);
        $page->assertSee('Duplicate')->assertDontSee('data-testid="eventTimes"', false)->assertSee('data-testid="meetings"', false)->assertSee('data-testid="eventLocationWords">Area one', false);
        $page->assertSee(self::shown(self::at('+2 days')))->assertSee('data-testid="save"', false)->assertDontSee('name="idempotencyKey"', false);
    }

    public function test_an_event_of_a_run_leads_to_all_events_in_its_series(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $day = substr(self::at('+300 days'), 0, 10);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['runEndsOn' => $day, 'firstOfRunId' => 'FirstFirstFirstFirst01']));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSee('href="http://localhost/admin/events?firstOfRunId=FirstFirstFirstFirst01" data-testid="runEvents">All events in this series</a>', false);
        $page->assertDontSee('The run ends on')->assertDontSee('The first of the run');
    }

    public function test_an_online_event_shows_its_link_and_a_place_elsewhere_its_words_as_plain_text(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['onlineLink' => 'https://meet.example.org/class'], ['place' => ['type' => 'online', 'area' => null, 'address' => null, 'words' => null]]));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([], ['place' => ['type' => 'elsewhere', 'area' => null, 'address' => null, 'words' => 'The <b>fair</b> grounds']]));

        $online = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $elsewhere = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $online->assertSee('value="https://meet.example.org/class"', false);
        $elsewhere->assertSee('The &lt;b&gt;fair&lt;/b&gt; grounds', false)->assertDontSee('<b>fair</b>', false);
    }

    public function test_an_event_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 404, self::refused('notFound', 'That was not found.'));

        $this->get('/admin/events/'.self::EVENT)->assertNotFound()->assertSee('That was not found.')->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_the_menu_offers_events_only_to_who_may_see_every_event_and_the_list_is_not_read_for_anyone_else(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView);
        $this->api->fallback('GET', '/api/v1/eventCategories', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));

        $page = $this->get('/admin/events')->assertForbidden()->assertSee('You do not have permission to do that.');

        self::assertMenuDisables($page, 'Events/Classes');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events'), 'The list, which answers anyone the calendar, is not read.');
    }

    public function test_an_events_page_is_not_read_for_a_person_whose_role_does_not_read_every_event(): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView);

        $this->get('/admin/events/'.self::EVENT)->assertForbidden()->assertSee('You do not have permission to do that.');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT), 'The event, which the read answers anyone published, is not read.');
    }

    /**
     * Every admin page of an event, each as a person opens it: its method, its address and what it sends.
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function eventPages(): array
    {
        $event = '/admin/events/'.self::EVENT;
        $person = $event.'/attendance/meetings/'.A::id('meeting').'/registrations/'.A::id('registration');

        return [
            'the list' => ['GET', '/admin/events', []],
            'the event' => ['GET', $event, []],
            'a new event from another' => ['GET', '/admin/events/new?from='.self::EVENT, []],
            'mark as posted' => ['GET', $event.'/listings/'.A::id('publisher').'/posting', []],
            'a change request' => ['GET', $event.'/changeRequests/'.A::id('changeRequest'), []],
            'the roster' => ['GET', $event.'/attendance', []],
            'a meeting\'s roster' => ['GET', $event.'/attendance/meetings/'.A::id('meeting'), []],
            'a person on the roster' => ['GET', $person, []],
            'completing a person' => ['GET', $person.'/completion', []],
        ];
    }

    /**
     * @param  string  $method  The page's method.
     * @param  string  $path  Its address.
     * @param  array<string, mixed>  $body  What it sends.
     */
    #[DataProvider('eventPages')]
    public function test_an_admin_page_of_an_event_asks_for_the_role_before_it_reads_anything(string $method, string $path, array $body): void
    {
        $this->holding(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $before = count($this->api->callsBesideTheOrganization());

        $page = $method === 'GET' ? $this->get($path) : $this->post($path, $body);

        $page->assertForbidden()->assertSee('data-code="permissionMissing"', false)->assertSee('You do not have permission to do that.');
        $asked = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], array_slice($this->api->callsBesideTheOrganization(), $before));
        $this->assertSame([], array_values(array_diff($asked, ['GET /api/v1/tokens/current'])), 'Nothing is read but what the check itself reads.');
    }
}
