<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Sessions\ShowSession;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\IncludedPages;
use Tests\Support\InPlace;

/**
 * The list of sessions and a session's page: what each asks the API, what it shows of the answer, what it offers for
 * each state the server answers, and every admin page of a session asking for the role that reads every session before
 * it reads anything (ADM-1, W-39, W-54, EVT-8, EVT-15).
 */
final class SessionPagesTest extends SessionsScreenTestCase
{
    public function test_the_list_shows_every_event_with_its_state_and_offers_new_event_and_book_an_area_to_who_may_manage(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([
            self::managed(),
            self::managed(['state' => 'private', 'runEndsOn' => substr(self::at('+60 days'), 0, 10)], ['id' => 'PrivateP', 'etag' => '"r4b958b58354526a1704f9fff73e47099"', 'title' => 'Held for a workshop', 'type' => 'event', 'program' => ['id' => 'EventPro', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'audience' => 'members', 'registration' => 'none']),
        ], 'nextOne'));
        $this->api->respond('GET', '/api/v1/categories', 200, A::list([['id' => self::CATEGORY, 'etag' => '"rf9954dcc33c12e515a06ccf3e19bbded"', 'name' => 'Sample category', 'comingSessionCount' => 0]]));

        $page = $this->get('/admin/sessions');

        self::assertAdminPage($page);
        $page->assertSee('Safety class one')->assertSee('<div class="text-secondary small">Class</div>', false)->assertSee('Draft')->assertSee('Area one');
        $page->assertSee('Held for a workshop')->assertSee('<div class="text-secondary small">Event</div>', false)->assertSee('Private: only admins see it')->assertSee('Not needed: just show up')->assertDontSee('How a person comes')->assertDontSee('People just come');
        $page->assertSee('Its run ends on '.(new \DateTimeImmutable(substr(self::at('+60 days'), 0, 10)))->format('l j F Y'));
        $page->assertSee(self::shown(self::at('+2 days')));
        $page->assertSee('href="http://localhost/admin/sessions/new" data-testid="newEvent"', false);
        $page->assertSee('href="http://localhost/admin/sessions/new?hold=1" data-testid="bookArea"', false);
        $page->assertDontSee('href="http://localhost/admin/sessions/new" data-mh-modal', false);
        $page->assertSee('href="http://localhost/admin/sessions?cursor=nextOne"', false);
        self::assertMenuOffers($page, 'Sessions');
    }

    public function test_an_empty_list_says_what_to_do(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/categories', 200, A::list([]));

        $this->get('/admin/sessions')->assertOk()->assertSee('No session yet.')->assertSee('data-testid="noEvents"', false);
    }

    public function test_a_person_who_may_only_view_sees_the_list_and_an_event_with_each_action_disabled(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([self::managed()]));
        $this->api->respond('GET', '/api/v1/categories', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());

        $list = $this->get('/admin/sessions')->assertOk();
        $page = $this->get('/admin/sessions/'.self::EVENT);

        self::assertAdminPage($page);
        $list->assertDontSee('/admin/sessions/new', false);
        self::assertControlDisabled($list, 'newEvent');
        self::assertControlDisabled($list, 'bookArea');
        foreach (['?from=', '/edit', 'action="http://localhost/admin/sessions/'.self::EVENT.'/'] as $action) {
            $page->assertDontSee($action, false);
        }
        foreach (['publishBox', 'save', 'duplicateSession', 'cancelBox'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $page->assertSee('Safety class one')->assertSee('data-testid="state">Draft', false);
        $page->assertSee('<fieldset disabled data-testid="eventOwnFields">', false)->assertSee('data-testid="eventNoPermission"', false);
    }

    public function test_the_list_and_an_event_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        foreach ([[self::managed()], []] as $sessions) {
            $this->assertControlsDisabledNotLeftOut('/admin/sessions', [PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView], function () use ($sessions): void {
                $this->api->respond('GET', '/api/v1/sessions', 200, A::list($sessions));
                $this->api->fallback('GET', '/api/v1/categories', 200, A::list([]));
                $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
                $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
            });
        }
        $session = self::managed();
        $this->assertControlsDisabledNotLeftOut('/admin/sessions/'.self::EVENT, [PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionPurchaseView, PermissionKey::EventsRegistrationView, PermissionKey::EventsRosterView, PermissionKey::EventsSessionWaitlistEntryView], function () use ($session): void {
            $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
            $this->scriptChoices();
            $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM.'/instructors', 200, A::list([['etag' => '"r60767608d1518e52b58a9eb4ef381d2d"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
            $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/registrations', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/purchases', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/waitlistEntries', 200, A::list([]));
        });
    }

    public function test_a_draft_is_its_form_and_offers_publish_duplicate_and_cancel_in_more(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"r6dc41fe06c34275ef008db30e6736f45"', ...self::program(self::PROGRAM, 'Sample program'), 'description' => "A first line.\nA second line.", 'descriptionText' => "A first line.\nA second line."]);

        $page = $this->get('/admin/sessions/'.self::EVENT);

        self::assertAdminPage($page);
        $page->assertSee('data-testid="publishBox"', false)->assertSee('data-testid="cancelBox"', false);
        $page->assertDontSee('data-testid="editEvent"', false)->assertDontSee('>Edit</a>', false)->assertDontSee('data-testid="giveTime"', false);
        $page->assertSeeInOrder(['data-testid="more"', 'data-testid="publishBox"', 'data-testid="duplicateSession"', 'data-testid="cancelBox"'], false);
        $page->assertSee('href="http://localhost/admin/sessions/new?from='.self::EVENT.'"', false);
        $page->assertSeeInOrder(['id="eventSessionSection"', 'id="eventProgramSection"', '</form>', 'id="eventRegistrationsSection"'], false);
        $page->assertSee('$20.00')->assertSee('$35.00')->assertSee('0 of 6 taken')->assertSee('You sign the liability waiver.');
        $page->assertDontSee('id="eventPaySection"', false)->assertDontSee('id="eventPeopleSection"', false)->assertDontSee('id="eventLinksSection"', false);
        $page->assertSeeInOrder(['data-testid="programFacts"', 'A first line.'], false);
        $page->assertSee('value="'.self::typed(self::at('+2 days')).'"', false)->assertSee('value="'.self::typed(self::at('+2 days +2 hours')).'"', false);
    }

    public function test_the_head_says_the_status_the_program_the_day_and_the_place_and_the_tabs_say_the_seats_and_what_it_asks(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed([
            'etag' => '"r41d40252cf18ed80fd889dc011917f48"',
            'state' => 'published', 'private' => true, 'instructorsNotCertified' => ['Avery Example'],
            'access' => ['areas' => [['id' => A::id('wood'), 'etag' => '"r11f6443dd60a5f9d39b4101c1013c907"', 'name' => 'Wood shop']], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 0, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []],
            'listings' => [['publisher' => ['id' => A::id('board'), 'etag' => '"rb36997a1d236dcfbb4361d66a41384ec"', 'name' => 'Sample board'], 'posted' => true, 'state' => 'posted', 'due' => null, 'url' => null, 'postedAt' => null, 'postedByIntegrationKey' => null, 'failure' => null, 'prepared' => null]],
        ], IncludedPages::fold([
            'etag' => '"rce2c0ab03e7460df541a4574fd35f182"',
            'registeredCount' => 4, 'registeredGuestCount' => 1, 'seats' => ['limit' => 6, 'left' => 2, 'state' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'instructors' => [['id' => A::id('avery'), 'etag' => '"rc5312c879eaa508e533084fd7dc0ab1d"', 'name' => 'Avery Example', 'photoUrl' => null]],
            'agreements' => [['etag' => '"r20744c89eeb640288e500db65ab0b359"', 'documentId' => A::id('rules'), 'versionNumber' => 1, 'title' => 'Shop rules']],
        ], ['agreements'])));

        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();

        $starts = (new \DateTimeImmutable(self::at('+2 days')))->setTimezone(new \DateTimeZone(self::ZONE));
        $ends = (new \DateTimeImmutable(self::at('+2 days +2 hours')))->setTimezone(new \DateTimeZone(self::ZONE));
        $times = $starts->format('a') === $ends->format('a') ? $starts->format('g:i').' to '.$ends->format('g:i a') : $starts->format('g:i a').' to '.$ends->format('g:i a');
        $head = InPlace::part($html, 'eventHead');
        $this->assertMatchesRegularExpression('#data-testid="state">Published</span>\s*<span class="badge[^"]*" data-testid="private">Private</span>#', $head);
        $this->assertStringContainsString('of <a href="http://localhost/admin/programs/'.self::PROGRAM.'" data-testid="sessionProgram">Sample program</a>', $head);
        $day = $starts->format($starts->format('Y') === (new \DateTimeImmutable('now', new \DateTimeZone(self::ZONE)))->format('Y') ? 'D j M' : 'D j M Y');
        $this->assertStringContainsString('data-testid="sessionWhen">'.$day.', '.$times.'</span>', $head, 'The day leaves out its year within this year.');
        $this->assertStringContainsString('data-testid="sessionPlace">Area one</span>', $head);
        $this->assertStringContainsString('data-testid="seatsTaken">4 of 6 taken</p>', InPlace::part($html, 'eventSeats'));
        $this->assertStringContainsString('data-testid="programFactToSign">Shop rules</dd>', $html);
        $this->assertMatchesRegularExpression('#data-testid="programFactAsks">\s*<ul class="mb-0 ps-3">\s*<li>You sign the liability waiver.</li>#', $html);
    }

    public function test_the_registrations_follow_the_form_and_who_teaches_it_stands_on_the_tab_session(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());

        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();

        $registrations = InPlace::part($html, ShowSession::PEOPLE);
        $this->assertStringContainsString('id="eventRegistrationsSection"', $registrations);
        $this->assertStringNotContainsString('data-testid="instructors"', $registrations, 'Who teaches it is no part of the registrations.');
        $this->assertMatchesRegularExpression('#id="eventSessionSection".*data-testid="whenAndWhere".*id="eventInstructors"[^>]*data-testid="instructors".*data-testid="description"#s', InPlace::part($html, ShowSession::FORM_PART), 'When and where, Who teaches it, What this session says of its own.');
        $this->assertStringContainsString('A session of a class is not published without one.', $html);
    }

    public function test_a_sessions_term_left_to_the_settings_is_drawn_as_the_value_in_force_and_left_as_drawn_is_not_sent(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $general = self::managed([], ['type' => 'event', 'program' => ['id' => 'EventPro', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'title' => 'Open evening',
            'registrationClosesSecondsBefore' => 0, 'cancellationFeePercent' => 100,
            'effectiveTerms' => ['registrationClosesSecondsBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelSecondsBefore' => 259200, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false]]);
        unset($general['cancelSecondsBefore']);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $general);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $general);

        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->getContent();
        $drawn = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'programId' => 'none',
            'private' => '0', 'registration' => 'here', 'seats' => '6', 'pricingLevels' => '', 'agreementsAsked' => '1', 'note' => '',
            'registrationClosesHoursBefore' => '0', 'cancelHoursBefore' => '72', 'cancellationFeePercent' => '100'];
        $this->patch('/admin/sessions/'.self::EVENT, [...$drawn, 'categoryIds' => [self::CATEGORY], 'drawn' => $drawn, 'etag' => self::EVENT_TAG,
            'registrationClosesHoursBefore' => ['amount' => '2', 'unit' => 'days'], 'cancelHoursBefore' => ['amount' => '3', 'unit' => 'days'], 'cancellationFeePercent' => '100']);

        $this->assertStringContainsString('name="drawn[cancelHoursBefore]" value="72"', $html, 'A term the session leaves to the settings is drawn as the value in force.');
        $this->assertSame([['registrationClosesSecondsBefore' => 172800]], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'), 'The term left as drawn stays the settings\'.');
    }

    public function test_a_published_event_is_saved_or_canceled_and_never_published_again(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 hour')], [
            'move' => ['movedAt' => self::at('-10 minutes'), 'reason' => 'The room was needed.'],
        ]));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertDontSee('data-testid="publishBox"', false)->assertSee('data-testid="save"', false)->assertDontSee('>Move</a>', false)->assertSee('data-testid="cancelBox"', false);
        $page->assertSee('Moved after it was published')->assertSee('The room was needed.')->assertSee('data-testid="moveReason"', false)->assertSee('data-testid="programLink"', false);
        $this->assertMatchesRegularExpression('#Moved <time datetime="[^"]+">[^<]+</time>\.</p>#', (string) $page->getContent(), 'The sentence closes on its full stop, with no space before it.');
        $page->assertDontSee('name="private"', false);
    }

    public function test_a_private_event_is_never_offered_publishing(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'private'], ['audience' => 'members', 'registration' => 'none']));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertDontSee('data-testid="publishBox"', false)->assertSee('data-testid="save"', false)->assertSee('data-testid="cancelBox"', false);
        $page->assertSee('data-testid="private">Private', false)->assertSee('data-testid="nobodyRegisters"', false)->assertDontSee('name="registration"', false);
    }

    public function test_a_canceled_event_shows_why_and_offers_nothing(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'canceled'], [
            'cancellation' => ['canceledAt' => self::at('-5 minutes'), 'reason' => 'The instructor is ill.'],
        ]));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertSee('data-testid="canceled"', false)->assertSee('The instructor is ill.')->assertSee(self::shown(self::at('-5 minutes')));
        foreach (['publishBox', 'cancelBox', 'duplicateSession', 'more'] as $box) {
            $page->assertDontSee('data-testid="'.$box.'"', false);
        }
        foreach (['/edit', '?from='] as $url) {
            $page->assertDontSee($url, false);
        }
        $page->assertSee('<fieldset class="mh-record__fields" data-testid="eventFields">', false);
        foreach (['eventOwnFields', 'eventPriceFields', 'eventOwnFieldsAfter'] as $group) {
            $page->assertSee('<fieldset disabled data-testid="'.$group.'">', false);
        }
        InPlace::assertDisabledIn((string) $page->getContent(), 'save', ShowSession::CANCELED);
    }

    public function test_an_event_that_has_ended_is_not_moved_published_or_canceled(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed([], ['over' => true]));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertSee('It has ended.')->assertDontSee('data-testid="publishBox"', false)->assertDontSee('data-testid="cancelBox"', false)->assertDontSee('name="startsAt"', false);
        $page->assertSee('Duplicate')->assertDontSee('data-testid="eventTimes"', false)->assertSee('data-testid="eventWhen"', false)->assertSee('data-testid="eventLocationWords">Area one', false);
        $page->assertSeeInOrder(['data-testid="eventWhen"', 'When', (new \DateTimeImmutable(self::at('+2 days')))->setTimezone(new \DateTimeZone(self::ZONE))->format('g:i')], false)->assertSee('data-testid="save"', false)->assertDontSee('name="idempotencyKey"', false);
    }

    public function test_an_event_of_a_run_leads_to_all_events_in_its_series(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $day = substr(self::at('+300 days'), 0, 10);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['runEndsOn' => $day, 'firstOfRunId' => 'FirstFir']));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertSee('href="http://localhost/admin/sessions?firstOfRunId=FirstFir" data-testid="runEvents">All sessions in this run</a>', false);
        $page->assertDontSee('The run ends on')->assertDontSee('The first of the run');
    }

    public function test_an_online_event_shows_its_link_and_a_place_elsewhere_its_words_as_plain_text(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['onlineLink' => 'https://meet.example.org/class'], ['place' => ['type' => 'online', 'area' => null, 'address' => null, 'words' => null]]));
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed([], ['place' => ['type' => 'elsewhere', 'area' => null, 'address' => null, 'words' => 'The <b>fair</b> grounds']]));

        $online = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $elsewhere = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $online->assertSee('value="https://meet.example.org/class"', false);
        $elsewhere->assertSee('The &lt;b&gt;fair&lt;/b&gt; grounds', false)->assertDontSee('<b>fair</b>', false);
    }

    public function test_an_event_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 404, self::refused('notFound', 'That was not found.'));

        $this->get('/admin/sessions/'.self::EVENT)->assertNotFound()->assertSee('That was not found.')->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_the_menu_offers_events_only_to_who_may_see_every_event_and_the_list_is_not_read_for_anyone_else(): void
    {
        $this->holding(PermissionKey::EventsProgramView, PermissionKey::EventsProgramMineView);
        $this->api->fallback('GET', '/api/v1/categories', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));

        $page = $this->get('/admin/sessions')->assertForbidden()->assertSee('You do not have permission to do that.');

        self::assertMenuDisables($page, 'Sessions');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessions'), 'The list, which answers anyone the calendar, is not read.');
    }

    public function test_an_events_page_is_not_read_for_a_person_whose_role_does_not_read_every_event(): void
    {
        $this->holding(PermissionKey::EventsProgramView, PermissionKey::EventsProgramMineView);

        $this->get('/admin/sessions/'.self::EVENT)->assertForbidden()->assertSee('You do not have permission to do that.');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessions/'.self::EVENT), 'The session, which the read answers anyone published, is not read.');
    }

    /**
     * Every admin page of a session, each as a person opens it: its method, its address and what it sends.
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function eventPages(): array
    {
        $session = '/admin/sessions/'.self::EVENT;
        $person = $session.'/attendance/registrations/'.A::id('registration');

        return [
            'the list' => ['GET', '/admin/sessions', []],
            'the session' => ['GET', $session, []],
            'a new session from another' => ['GET', '/admin/sessions/new?from='.self::EVENT, []],
            'mark as posted' => ['GET', $session.'/listings/'.A::id('publisher').'/posting', []],
            'a change request' => ['GET', $session.'/change-requests/'.A::id('changeRequest'), []],
            'the roster' => ['GET', $session.'/attendance', []],
            'a person on the roster' => ['GET', $person, []],
            'completing a person' => ['GET', $person.'/completion', []],
        ];
    }

    /**
     * @param  array<string, mixed>  $body  What it sends.
     */
    #[DataProvider('eventPages')]
    public function test_an_admin_page_of_an_event_asks_for_the_role_before_it_reads_anything(string $method, string $path, array $body): void
    {
        $this->holding(PermissionKey::EventsProgramView, PermissionKey::EventsProgramMineView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $before = count($this->api->callsBesideTheOrganization());

        $page = $method === 'GET' ? $this->get($path) : $this->post($path, $body);

        $page->assertForbidden()->assertSee('data-code="permissionMissing"', false)->assertSee('You do not have permission to do that.');
        $asked = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], array_slice($this->api->callsBesideTheOrganization(), $before));
        $this->assertSame([], array_values(array_diff($asked, ['GET /api/v1/tokens/current'])), 'Nothing is read but what the check itself reads.');
    }
}
