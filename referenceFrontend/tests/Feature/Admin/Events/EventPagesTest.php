<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The list of events and an event's page (docs/design.md ADM-1, W-39, W-54, EVT-8, EVT-15): what each
 * asks the API, what it shows of the answer, and what it offers for each state the server answers.
 */
final class EventPagesTest extends EventsScreenTestCase
{
    public function test_the_list_shows_every_event_with_its_state_and_offers_new_event_and_book_an_area_to_who_may_manage(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->api->answer('GET', '/api/v1/managedEvents', 200, A::list([
            self::managed(),
            self::managed(['state' => 'private', 'runEndsOn' => substr(self::at('+60 days'), 0, 10)], ['id' => 'PrivatePrivatePrivate01', 'title' => 'Held for a meeting', 'type' => 'generalEvent', 'course' => null, 'audience' => 'members', 'registration' => 'none']),
        ], 'nextOne'));
        $this->api->answer('GET', '/api/v1/eventCategories', 200, A::list([['id' => self::CATEGORY, 'etag' => '"rf9954dcc33c12e515a06ccf3e19bbded"', 'name' => 'Sample category']]));

        $page = $this->get('/admin/events');

        self::assertAdminPage($page);
        $page->assertSee('Safety class one')->assertSee('A class of Sample course')->assertSee('Draft')->assertSee('Area one');
        $page->assertSee('Held for a meeting')->assertSee('Private: only admins see it')->assertSee('Not needed: just show up')->assertDontSee('How a person comes')->assertDontSee('People just come');
        $page->assertSee('Its run ends on '.(new \DateTimeImmutable(substr(self::at('+60 days'), 0, 10)))->format('l j F Y'));
        $page->assertSee(self::shown(self::at('+2 days')));
        $page->assertSee('href="http://localhost/admin/events/new" data-mh-modal', false);
        $page->assertSee('href="http://localhost/admin/events/new?hold=1" data-mh-modal', false);
        $page->assertSee('href="http://localhost/admin/events?cursor=nextOne"', false);
        self::assertMenuOffers($page, 'Events');
    }

    public function test_an_empty_list_says_what_to_do(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->api->answer('GET', '/api/v1/managedEvents', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/eventCategories', 200, A::list([]));

        $this->get('/admin/events')->assertOk()->assertSee('No event yet.')->assertSee('data-testid="noEvents"', false);
    }

    public function test_a_person_who_may_only_view_sees_the_list_and_an_event_with_each_action_disabled(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll);
        $this->api->answer('GET', '/api/v1/managedEvents', 200, A::list([self::managed()]));
        $this->api->answer('GET', '/api/v1/eventCategories', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed());

        $list = $this->get('/admin/events')->assertOk();
        $page = $this->get('/admin/events/'.self::EVENT);

        self::assertAdminPage($page);
        $list->assertDontSee('/admin/events/new', false);
        self::assertControlDisabled($list, 'newEvent');
        self::assertControlDisabled($list, 'bookArea');
        foreach (['/meetings', '/repeats/new', '?from=', '/edit', 'action="http://localhost/admin/events/'.self::EVENT.'/'] as $action) {
            $page->assertDontSee($action, false);
        }
        foreach (['publishBox', 'setMeetings', 'editEvent', 'repeatEvent', 'duplicateEvent', 'cancelBox'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $page->assertSee('Safety class one')->assertSee('data-testid="state">Draft', false);
    }

    public function test_the_list_and_an_event_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        foreach ([[self::managed()], []] as $events) {
            $this->assertControlsDisabledNotLeftOut('/admin/events', [PermissionKey::EventsEventViewAll], function () use ($events): void {
                $this->api->answer('GET', '/api/v1/managedEvents', 200, A::list($events));
                $this->api->fallback('GET', '/api/v1/eventCategories', 200, A::list([]));
                $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));
                $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
            });
        }
        foreach ([self::managed(), self::managed([], ['meetings' => []])] as $event) {
            $this->assertControlsDisabledNotLeftOut('/admin/events/'.self::EVENT, [PermissionKey::EventsEventViewAll, PermissionKey::EventsRegistrationViewAll], function () use ($event): void {
                $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, $event);
                $this->api->fallback('GET', '/api/v1/courses/'.self::COURSE.'/instructors', 200, A::list([['etag' => '"r60767608d1518e52b58a9eb4ef381d2d"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
                $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/registrations', 200, A::list([]));
                $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/purchases', 200, A::list([]));
                $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/waitlistEntries', 200, A::list([]));
            });
        }
    }

    public function test_a_draft_offers_publish_times_and_place_change_repeat_start_from_and_cancel(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed());

        $page = $this->get('/admin/events/'.self::EVENT);

        self::assertAdminPage($page);
        $page->assertSee('data-testid="publishBox"', false)->assertSee('data-testid="cancelBox"', false);
        $page->assertSee('>Times and location</a>', false)->assertSee('>Edit</a>', false)->assertSee('>Repeat</a>', false);
        $page->assertSee('href="http://localhost/admin/events/new?from='.self::EVENT.'" data-mh-modal data-mh-page data-testid="duplicateEvent">Duplicate', false);
        $page->assertSee('$20.00')->assertSee('$35.00')->assertSee('6 left of 6')->assertSee('You sign the liability waiver.');
        $page->assertSee('From 0 to 17: attends with a guardian')->assertSee('A first line.<br>', false);
        $page->assertSee(self::shown(self::at('+2 days')))->assertSee(self::shown(self::at('+2 days +2 hours')));
    }

    public function test_a_published_event_is_moved_canceled_and_repeated_and_never_published_again(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 hour')], [
            'move' => ['movedAt' => self::at('-10 minutes'), 'reason' => 'The room was needed.'],
        ]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertDontSee('data-testid="publishBox"', false)->assertSee('>Move</a>', false)->assertSee('data-testid="cancelBox"', false)->assertSee('>Repeat</a>', false);
        $page->assertSee('Moved after it was published')->assertSee('The room was needed.');
    }

    public function test_a_private_event_is_never_offered_publishing(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed(['state' => 'private'], ['audience' => 'members', 'registration' => 'none']));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertDontSee('data-testid="publishBox"', false)->assertSee('>Times and location</a>', false)->assertSee('data-testid="cancelBox"', false)->assertSee('>Repeat</a>', false);
        $page->assertSee('Private: only admins see it')->assertSeeInOrder(['<dt>Registration</dt>', 'Not needed: just show up'], false)->assertDontSee('How a person comes');
    }

    public function test_a_canceled_event_shows_why_and_offers_nothing(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed(['state' => 'canceled'], [
            'cancellation' => ['canceledAt' => self::at('-5 minutes'), 'reason' => 'The instructor is ill.'],
        ]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSee('data-testid="canceled"', false)->assertSee('The instructor is ill.')->assertSee(self::shown(self::at('-5 minutes')));
        foreach (['publishBox', 'cancelBox'] as $box) {
            $page->assertDontSee('data-testid="'.$box.'"', false);
        }
        foreach (['/meetings', '/edit', '/repeats/new', '?from='] as $address) {
            $page->assertDontSee($address, false);
        }
    }

    public function test_an_event_whose_last_meeting_ended_is_not_moved_published_or_canceled(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed([], ['over' => true]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSee('Its last meeting has ended.')->assertDontSee('data-testid="publishBox"', false)->assertDontSee('data-testid="cancelBox"', false)->assertDontSee('/meetings', false);
        $page->assertSee('>Repeat</a>', false)->assertSee('Duplicate');
    }

    public function test_an_event_of_a_run_says_the_day_its_run_ends_and_leads_to_the_first(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll);
        $day = substr(self::at('+300 days'), 0, 10);
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed(['runEndsOn' => $day, 'firstOfRunId' => 'FirstFirstFirstFirst01']));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSee('The run ends on '.(new \DateTimeImmutable($day))->format('l j F Y').'.');
        $page->assertSee('href="http://localhost/admin/events/FirstFirstFirstFirst01">The first of the run', false);
    }

    public function test_an_online_event_shows_its_link_and_a_place_elsewhere_its_words_as_plain_text(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll);
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed(['onlineLink' => 'https://meet.example.org/class'], ['place' => ['type' => 'online', 'area' => null, 'address' => null, 'words' => null]]));
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed([], ['place' => ['type' => 'elsewhere', 'area' => null, 'address' => null, 'words' => 'The <b>fair</b> grounds']]));

        $online = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $elsewhere = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $online->assertSee('data-testid="placeWords">Online', false)->assertSee('https://meet.example.org/class');
        $elsewhere->assertSee('The &lt;b&gt;fair&lt;/b&gt; grounds', false)->assertDontSee('<b>fair</b>', false);
    }

    public function test_an_event_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll);
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 404, self::refused('notFound', 'That was not found.'));

        $this->get('/admin/events/'.self::EVENT)->assertNotFound()->assertSee('That was not found.')->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_the_menu_offers_events_only_to_who_may_see_every_event(): void
    {
        $this->holding(PermissionKey::EventsCourseView);
        $this->api->answer('GET', '/api/v1/eventCategories', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/courses', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/managedEvents', 403, A::refusal('permissionMissing', 'You may not see every event.', [], 'events.event.viewAll'));

        $page = $this->get('/admin/events')->assertForbidden()->assertSee('You may not see every event.');

        self::assertMenuDisables($page, 'Events');
    }
}
