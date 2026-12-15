<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Sessions\CreateSession;
use App\Http\Controllers\Admin\Sessions\ShowSession;
use App\Support\Kit\NoPermission;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers;

/**
 * The page that makes a session (docs/design.md W-39, W-54, D317), drawn by the session's own view with no
 * session, with the client faked: New session, Duplicate, Book an area and Schedule a class, each under the record
 * head with its title, its button, Back alone to where it leads, and neither More nor Discard; the sections a
 * new session sends, and none it does not; every field and the button drawn disabled for a person who may not
 * make a session; and a refusal coming back to the page it was sent from, at its field, with what was typed.
 */
final class NewSessionPageTest extends SessionsScreenTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** The idempotency key a new program is made with. */
    private const string PROGRAM_KEY = 'fedcba9876543210fedcba9876543210';

    /** What an admin who makes sessions holds. */
    private const array MAKER = [PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionPublisherEdit];

    public function test_new_event_is_a_page_under_the_record_head_with_create_and_back_alone_to_events(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('<h1 class="page-title">New session</h1>', $head);
        $this->assertStringContainsString('data-testid="save">Create</button>', $head, 'Create, which can be pressed from the start.');
        $this->assertStringContainsString('href="http://localhost/admin/sessions" title="Back to Sessions" data-testid="back"', $head);
        $this->assertStringNotContainsString('data-testid="more"', $head, 'No More.');
        $this->assertStringNotContainsString('data-testid="discard"', $head, 'No Discard.');
        $this->assertStringContainsString('action="http://localhost/admin/sessions"', $html);
        $this->assertMatchesRegularExpression('#<form id="eventForm"[^>]*data-mh-page[^>]*data-testid="eventForm"#', $html, 'Its answer is another address, so it is sent as a page.');
        foreach (['eventDetailsSection', 'eventDateSection', 'eventRegistrationSection', 'eventAccessSection', 'eventLinksSection', 'eventPeopleSection'] as $section) {
            $this->assertStringContainsString('id="'.$section.'"', $html, $section);
        }
        foreach (['sectionPay', 'eventRanges', 'eventNotices', 'registrations', 'waitlist'] as $absent) {
            $this->assertStringNotContainsString('"'.$absent.'"', $html, "{$absent} is not drawn: it is of a session that exists.");
        }
        $this->assertStringContainsString('data-testid="newEventLine">', $html);
        $this->assertStringContainsString('It is created as a draft, which nobody else sees until it is published.', $html);
        $this->assertStringContainsString('name="startsAt"', $html);
        $this->assertStringContainsString('name="repeat"', $html, 'Its date and time with Repeat under them.');
    }

    public function test_duplicate_names_the_event_it_starts_from_and_back_leads_to_that_event(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();
        $from = self::managed(['state' => 'published'], ['type' => 'event', 'program' => ['id' => self::EVENT_PROGRAM, 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open night'], 'title' => 'Open night']);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $from);

        $html = (string) $this->get('/admin/sessions/new?from='.self::EVENT)->assertOk()->getContent();
        $day = (new \DateTimeImmutable($from['startsAt']))->setTimezone(new \DateTimeZone(self::ZONE))->format('D j M');

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('<h1 class="page-title">Duplicate the session</h1>', $head);
        $this->assertStringContainsString('data-testid="save">Create</button>', $head);
        $this->assertStringContainsString('href="http://localhost/admin/sessions/'.self::EVENT.'" title="Back to Open night" data-testid="back"', $head);
        $this->assertStringContainsString('Starting from Open night, '.$day.': what you leave empty is taken from it, all but its date and time.', $html);
        $this->assertStringContainsString('name="fromSessionId" value="'.self::EVENT.'"', $html);
    }

    public function test_book_an_area_says_book_the_area_and_posts_nowhere(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/sessions/new?hold=1')->assertOk()->getContent();

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('<h1 class="page-title">Book an area</h1>', $head);
        $this->assertStringContainsString('data-testid="save">Book the area</button>', $head);
        $this->assertStringContainsString('href="http://localhost/admin/sessions" title="Back to Sessions" data-testid="back"', $head);
        $this->assertStringNotContainsString('data-testid="postingCard"', $html, 'A private use of an area is posted nowhere.');
        $this->assertStringContainsString('name="hold" value="1"', $html);
        $this->assertMatchesRegularExpression('#name="private" value="1" checked[^>]*>#', $html);
    }

    public function test_schedule_a_class_draws_its_program_as_words_and_back_leads_to_the_program(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk()->getContent();

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('<h1 class="page-title">New session</h1>', $head);
        $this->assertStringContainsString('href="http://localhost/admin/programs/'.self::PROGRAM.'" title="Back to Sample program" data-testid="back"', $head);
        $this->assertStringContainsString('data-testid="programWords"', $html, 'Its program as words.');
        $this->assertStringContainsString('name="fixedProgram" value="'.self::PROGRAM.'"', $html);
        $this->assertStringNotContainsString('data-testid="programChoice"', $html, 'No combobox: the program is fixed.');
    }

    public function test_a_new_event_asks_its_access_links_store_items_and_instructors_and_create_sends_them_and_sets_the_links_and_instructors(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate, PermissionKey::EventsSessionLinkEdit, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView, PermissionKey::MembersItemCreate, PermissionKey::MembersItemEdit]);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/items', 200, A::list([ItemAnswers::item('kit', 'Starter kit')]));
        $this->api->respond('POST', '/api/v1/programs', 201, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());
        $this->api->respond('PUT', '/api/v1/sessions/'.self::EVENT.'/links', 200, self::managed());
        $this->api->respond('PUT', '/api/v1/sessions/'.self::EVENT.'/instructors', 200, self::managed());

        $html = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();
        foreach (['eventAccessGroup', 'eventLinksGroup', 'listedItems', 'eventInstructorPicks'] as $group) {
            $this->assertStringContainsString('data-testid="'.$group.'"', $html, $group.' is asked on the new session\'s page.');
        }
        $this->assertSame(1, preg_match('#data-testid="newProgramFields".*data-testid="listedItems"#s', $html), 'Store items are a new program\'s.');
        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/people"', $html, 'Instructors are searched from the roll.');
        $this->assertSame(1, preg_match('#name="access\[drawn\]" value="([^"]*)"#', $html, $access));
        $this->assertSame(1, preg_match('#name="linksDrawn" value="([^"]*)"#', $html, $links));

        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => 'new', 'name' => 'Open night', 'registration' => 'here',
            'access' => ['sent' => '1', 'drawn' => html_entity_decode($access[1] ?? ''), 'areaIds' => [A::id('shop')], 'startsBeforeMinutes' => '15', 'endsAfterMinutes' => '15', 'instructorFirstAtOutsideDoors' => '1'],
            'linksDrawn' => html_entity_decode($links[1] ?? ''), 'links' => [['title' => 'Slides', 'url' => 'https://example.org/slides', 'position' => '']],
            'itemIdsDrawn' => '1', 'itemIdsListed' => '', 'itemIds' => [A::id('kit')],
            'instructorIds' => [A::id('sam')],
        ])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $program = (array) $this->api->callsTo('POST', '/api/v1/programs')[0]['body'];
        $made = (array) $this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions')[0]['body'];
        $this->assertSame(['areaIds' => [A::id('shop')], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []], $made['access'] ?? null, 'Access changed from what was drawn is sent with the session.');
        $this->assertSame([A::id('kit')], $program['itemIds'] ?? null, 'The Store items are sent with the program.');
        $this->assertArrayNotHasKey('itemIds', $made);
        $this->assertSame([['links' => [['title' => 'Slides', 'url' => 'https://example.org/slides', 'description' => '']]]], array_column($this->api->callsTo('PUT', '/api/v1/sessions/'.self::EVENT.'/links'), 'body'));
        $this->assertSame([['personIds' => [A::id('sam')]]], array_column($this->api->callsTo('PUT', '/api/v1/sessions/'.self::EVENT.'/instructors'), 'body'));
    }

    public function test_a_new_program_draws_a_line_for_each_of_the_organizations_age_bands_and_create_sends_them(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate]);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/programs', 201, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());

        $html = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();
        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => 'new', 'name' => 'Open night',
            'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => '0', 'line' => 'notAtAll'], ['fromAge' => '16', 'line' => 'withGuardian'], ['fromAge' => '18', 'line' => 'alone']]],
        ])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        foreach ([0 => '0', 1 => '16', 2 => '18'] as $place => $fromAge) {
            $this->assertStringContainsString('<input type="hidden" name="whoCanCome[ageLines]['.$place.'][fromAge]" value="'.$fromAge.'">', $html);
            $this->assertStringContainsString('name="whoCanCome[ageLines]['.$place.'][line]" value="alone" checked', $html, 'Each band starts on its own.');
        }
        $this->assertStringNotContainsString('until it is created', $html);
        $this->assertSame(['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian'], ['fromAge' => 18, 'line' => 'alone']]],
            ((array) $this->api->callsTo('POST', '/api/v1/programs')[0]['body'])['whoCanCome'] ?? null);
        $this->assertArrayNotHasKey('whoCanCome', (array) $this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions')[0]['body'], 'Who can come is the program\'s.');
    }

    public function test_a_refused_link_after_the_event_is_made_leads_to_its_page_with_the_refusal_and_the_links_typed(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionLinkEdit);
        $this->scriptChoices();
        $words = 'Give a link a web address that starts with https.';
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['links' => []]));
        $this->api->respond('PUT', '/api/v1/sessions/'.self::EVENT.'/links', 400, self::refused('invalidArgument', $words, ['links.0.url' => $words]));
        $html = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#name="linksDrawn" value="([^"]*)"#', $html, $links));

        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::EVENT_PROGRAM,
            'linksDrawn' => html_entity_decode($links[1] ?? ''), 'links' => [['title' => 'Slides', 'url' => 'ftp://example.org/slides', 'position' => '']]])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions'), 'The session is made once.');
        $page->assertSee($words)->assertSee('value="ftp://example.org/slides"', false);
    }

    public function test_a_refused_instructor_after_the_event_is_made_is_named_on_its_page_as_not_added(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionLinkEdit);
        $this->scriptChoices();
        $words = 'Only the program\'s instructors teach its classes.';
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $this->api->respond('PUT', '/api/v1/sessions/'.self::EVENT.'/instructors', 422, self::refused('notProgramInstructor', $words, []));

        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::EVENT_PROGRAM, 'instructorIds' => [A::id('sam')], 'mhPillNames' => ['instructorIds' => [A::id('sam') => 'Sam Example']]])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertSee($words)->assertSee('Not added: Sam Example.');
    }

    public function test_a_program_chosen_on_the_form_offers_that_program_s_instructors_and_with_script_off_show_draws_them(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramInstructorView, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView]);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/people"', $html, 'With no program chosen, the instructors are searched from the roll.');
        $this->assertStringContainsString('name="'.CreateSession::SHOW_PROGRAM.'"', $html);

        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::PROGRAM, CreateSession::SHOW_PROGRAM => '1'])->assertRedirect('http://localhost/admin/sessions/new');
        $this->scriptChoices();
        $again = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions'), 'Nothing is made.');
        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/programInstructors?within='.self::PROGRAM.'"', $again, 'The class chosen offers its program\'s instructors.');
        $this->assertStringNotContainsString('name="'.CreateSession::SHOW_PROGRAM.'"', $again, 'The program is known.');
    }

    public function test_a_pick_of_the_program_draws_again_its_facts_and_its_instructors_in_place_and_search_sends_no_field_in_an_address(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramInstructorView, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView]);
        $this->scriptChoices();

        $plain = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();
        $this->scriptChoices();
        $picked = (string) $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk()->getContent();

        $box = HTMLDocument::createFromString($plain, LIBXML_NOERROR)->querySelector('[data-mh-combobox]:has([data-testid="programChoice"])');
        $this->assertNotNull($box, 'The page draws the program\'s combobox.');
        $this->assertSame([ShowSession::PROGRAM_FACTS.' '.ShowSession::INSTRUCTOR_PICKS, 'http://localhost/admin/sessions/new', 'program'],
            [$box->getAttribute('data-mh-combobox-redraws'), $box->getAttribute('data-mh-combobox-redraw-at'), $box->getAttribute('data-mh-combobox-redraw-key')], 'A pick draws the facts and the instructors again from the page for the program picked.');
        $search = $box->querySelector('[data-mh-combobox-send]');
        $this->assertSame(['http://localhost/admin/picks/programs', 'post'], [$search?->getAttribute('formaction'), $search?->getAttribute('formmethod')], 'With script off, Search sends the form by POST, so no field of it stands in an address.');
        $this->assertStringNotContainsString('data-testid="programFacts"', InPlace::part($plain, ShowSession::PROGRAM_FACTS), 'Before a pick the part draws nothing.');
        $this->assertStringContainsString('data-testid="programFacts"', InPlace::part($picked, ShowSession::PROGRAM_FACTS), 'For the program picked, its facts.');
        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/people"', InPlace::part($plain, ShowSession::INSTRUCTOR_PICKS));
        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/programInstructors?within='.self::PROGRAM.'"', InPlace::part($picked, ShowSession::INSTRUCTOR_PICKS), 'For a class picked, its program\'s instructors.');
    }

    public function test_a_new_class_offers_its_program_s_instructors_alone(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramInstructorView]);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/programInstructors?within='.self::PROGRAM.'"', $html, 'A class\'s instructors are searched among its program\'s.');
        $this->assertStringContainsString('value="add instructorIds instructors '.self::PROGRAM.'"', $html, 'With script off, Add opens the same search.');
    }

    public function test_the_instructors_are_drawn_with_their_add_disabled_for_a_person_who_may_not_search_the_roll(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();

        $line = substr($html, (int) strpos($html, 'data-testid="eventInstructorPicks"'));
        $line = substr($line, 0, (int) strpos($line, '</fieldset>'));
        $this->assertStringContainsString(NoPermission::WORDS, $line);
        $this->assertMatchesRegularExpression('#<button[^>]*data-mh-pills-add[^>]*disabled#', $line, 'Add an instructor is drawn disabled.');
    }

    public function test_every_field_and_create_are_drawn_disabled_for_a_person_who_may_not_make_an_event(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();

        $page = $this->get('/admin/sessions/new')->assertOk();

        self::assertControlDisabled($page, 'save');
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<fieldset disabled[^>]*data-testid="eventOwnFields"#', $html);
        $this->assertMatchesRegularExpression('#<fieldset disabled[^>]*data-testid="eventTimes"#', $html);
        $this->assertMatchesRegularExpression('#<fieldset disabled[^>]*data-testid="eventPriceFields"#', $html);
    }

    public function test_a_refusal_comes_back_to_the_page_it_was_sent_from_at_its_field_with_what_was_typed(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();
        $words = 'Give it a note of 2000 characters at most.';
        $this->api->respond('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 400, self::refused('invalidArgument', $words, ['note' => $words]));

        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::PROGRAM, 'fixedProgram' => self::PROGRAM, 'note' => 'Bring gloves.'])
            ->assertRedirect('http://localhost/admin/sessions/new?program='.self::PROGRAM);
        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk();

        self::assertNoteKept($page, $words);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part((string) $page->getContent(), 'eventHead'), 'The head starts with its changes not saved.');
    }

    public function test_the_program_is_asked_first_in_a_combobox_whose_rows_end_with_new_program(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();
        $next = self::at('+4 days');
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([
            ['etag' => '"r3cea489a4b7dd35882f13a3ea8256ca9"', ...self::program(self::PROGRAM, 'Sample safety class'), 'nextSession' => ['id' => self::EVENT, 'etag' => '"r8a1b52a83fedf694f8ff3e0f632184b5"', 'title' => 'Sample safety class', 'startsAt' => $next], 'instructorCount' => 3],
            ['etag' => '"r9a8354db0ca2b85cdbab37689b2c364f"', ...self::program(self::EVENT_PROGRAM, 'Wood Wednesday'), 'type' => 'event'],
        ]));

        $html = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();
        $rows = (string) $this->get('/admin/picks/programs?search=wood')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="eventDetailsSection".*?data-mh-combobox-source="http://localhost/admin/picks/programs".*?data-testid="newProgramFields".*?data-testid="thisSession"#s', $html, 'Program comes first, then the new program\'s fields, then This session.');
        $this->assertSame('wood', $this->api->callsTo('GET', '/api/v1/programs')[0]['query']['search'] ?? null, 'The programs are searched by the server.');
        preg_match_all('#data-mh-combobox-option data-id="([^"]+)"#', $rows, $ids);
        $this->assertSame([self::PROGRAM, self::EVENT_PROGRAM, 'new'], $ids[1], 'New program… is always the last row.');
        $day = (new \DateTimeImmutable($next))->setTimezone(new \DateTimeZone(self::ZONE))->format('D j M');
        $this->assertMatchesRegularExpression('#data-id="'.self::PROGRAM.'" data-name="Sample safety class"\s+data-detail="Next '.$day.' · 3 instructors"\s+data-type="Class"#', $rows, 'Each row says its type and its next session.');
        $this->assertMatchesRegularExpression('#data-id="'.self::EVENT_PROGRAM.'" data-name="Wood Wednesday"\s+data-detail="Nothing scheduled"\s+data-type="Event"#', $rows);
        $this->assertMatchesRegularExpression('#data-id="new" data-name="New program…"\s+data-detail="Make an event program here, with this session as its first"#', $rows);
        $this->assertStringContainsString('href="http://localhost/admin/sessions/new?program=new"', $rows, 'With script off, New program… opens New session with it chosen.');
    }

    public function test_new_program_unfolds_the_fields_of_a_new_event_program_shown_only_while_it_is_chosen(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate, PermissionKey::MembersItemCreate, PermissionKey::MembersItemEdit]);
        $this->scriptChoices();

        $plain = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();
        $chosen = (string) $this->get('/admin/sessions/new?program=new')->assertOk()->getContent();

        $folded = self::newProgramFields($plain);
        $this->assertSame('programId:new', $folded->getAttribute('data-mh-shown-when'), 'Shown while New program… is chosen, as the combobox picks it.');
        $this->assertTrue($folded->hasAttribute('hidden'), 'Folded while no program is chosen.');
        $unfolded = self::newProgramFields($chosen);
        $this->assertFalse($unfolded->hasAttribute('hidden'), 'Unfolded where New program… is chosen.');
        $this->assertMatchesRegularExpression('#<input type="hidden" name="programId" value="new"#', $chosen, 'The combobox holds New program….');
        $fields = (string) $unfolded->innerHTML;
        $this->assertStringContainsString('data-testid="newProgramType"', $fields);
        $this->assertMatchesRegularExpression('#data-testid="newProgramType">.*?<p class="mb-0">Event</p>#s', $fields, 'Its type is Event, as words.');
        foreach (['name="name"', 'name="description"', 'name="picture"', 'data-testid="newProgramCategories"', 'name="whoCanCome[audience]"', 'name="agreementsAsked"', 'name="seats"', 'name="pricingLevels[__place__][memberPrice]"',
            'Switch pricing level', 'name="keepsMaterialsFee"', 'data-testid="listedItems"', 'name="programIdempotencyKey"'] as $field) {
            $this->assertStringContainsString($field, $fields, $field.' is among the new program\'s fields.');
        }
        $this->assertStringNotContainsString('data-testid="programFacts"', $plain, 'No program is known: nothing is set on one.');
    }

    public function test_create_with_new_program_sends_create_program_of_type_event_then_create_session_under_it(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate]);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/programs', 201, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());

        $this->post('/admin/sessions', self::withNewProgram())->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $writes = array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET'));
        $this->assertSame(['POST /api/v1/programs', 'POST /api/v1/programs/'.self::EVENT_PROGRAM.'/sessions'], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $writes), 'The program first, then the session under it.');
        $this->assertSame(['name' => 'Open night', 'type' => 'event', 'description' => 'Bring a project.', 'pricingLevels' => [['memberPrice' => ['amount' => 0, 'currency' => 'USD'], 'nonmemberPrice' => ['amount' => 500, 'currency' => 'USD']]],
            'seats' => 30, 'categoryIds' => [self::CATEGORY], 'agreementsAsked' => true, 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => []]], $writes[0]['body'], 'The program\'s fields, of type Event.');
        $this->assertSame(['startsAt' => self::newStart(), 'private' => false, 'note' => 'Doors at six.', 'registration' => 'here'], $writes[1]['body'], 'The session\'s own fields alone.');
        $this->assertSame([self::PROGRAM_KEY, self::KEY], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $writes), 'Each create goes with a key of its own.');
    }

    public function test_a_new_program_following_the_organizations_settings_sends_its_terms_and_the_materials_fee_as_null(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate]);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/programs', 201, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());

        $this->post('/admin/sessions', [...self::withNewProgram(), 'followsOrganizationSettings' => '1'])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $program = (array) $this->api->callsTo('POST', '/api/v1/programs')[0]['body'];
        $sent = array_intersect_key($program, array_flip(['registrationClosesHoursBefore', 'cancelHoursBefore', 'cancellationFeePercent', 'keepsMaterialsFee']));
        ksort($sent);
        $this->assertSame(['cancelHoursBefore' => null, 'cancellationFeePercent' => null, 'keepsMaterialsFee' => null, 'registrationClosesHoursBefore' => null], $sent, 'Each follows the setting, the materials fee with them.');
    }

    public function test_a_picture_refused_between_the_two_creates_leaves_the_program_and_makes_the_session_and_its_page_says_so(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate, PermissionKey::EventsProgramEdit, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionChangeRequestListView]);
        $this->scriptChoices();
        $words = 'Send a picture no larger than 5 MB.';
        $this->api->respond('POST', '/api/v1/programs', 201, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);
        $this->api->respond('PUT', '/api/v1/programs/'.self::EVENT_PROGRAM.'/picture', 400, self::refused('invalidArgument', $words, []));
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());

        $this->post('/admin/sessions', [...self::withNewProgram(), 'picture' => UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\npicture")])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();

        $writes = array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET'));
        $this->assertSame(['POST /api/v1/programs', 'PUT /api/v1/programs/'.self::EVENT_PROGRAM.'/picture', 'POST /api/v1/programs/'.self::EVENT_PROGRAM.'/sessions'],
            array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $writes), 'The program, its picture refused, then the session all the same.');
        $this->assertStringContainsString(e("The program's picture was not saved: ".$words), $page, 'The session\'s page says the picture was not saved.');
    }

    public function test_a_session_refused_after_its_new_program_was_made_comes_back_for_that_program_and_create_sends_the_session_alone(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate]);
        $this->scriptChoices();
        $words = 'Give a note of 2000 characters at most.';
        $this->api->respond('POST', '/api/v1/programs', 201, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 400, self::refused('invalidArgument', $words, ['note' => $words]));
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());
        $this->api->respond('GET', '/api/v1/programs/'.self::EVENT_PROGRAM, 200, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);

        $this->post('/admin/sessions', self::withNewProgram())->assertRedirect('http://localhost/admin/sessions/new?program='.self::EVENT_PROGRAM);
        $html = (string) $this->get('/admin/sessions/new?program='.self::EVENT_PROGRAM)->assertOk()->getContent();
        $this->post('/admin/sessions', self::newAsDrawn($html))->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $this->assertStringContainsString('data-testid="programMade">'.e(CreateSession::programMade('Open night', null)), $html, 'The page says the program was created and the session was not.');
        $this->assertStringContainsString('data-testid="programLink">Open night</a>', $html, 'The new program, as words.');
        $this->assertStringNotContainsString('data-testid="newProgramFields"', $html, 'Its fields are not asked again.');
        $this->assertStringContainsString('Doors at six.</textarea>', $html, 'The session\'s fields are kept.');
        $this->assertStringContainsString('value="'.self::typed(self::newStart()).'"', $html);
        $this->assertStringContainsString($words, $html);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/programs'), 'The program is made once.');
        $sessions = array_column($this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions'), 'body');
        $this->assertCount(2, $sessions);
        $this->assertSame($sessions[0], $sessions[1], 'Create sends the session alone, as it was typed.');
    }

    /**
     * New session as sent with New program… chosen and its fields typed, and the session's own.
     *
     * @return array<string, mixed>
     */
    private static function withNewProgram(): array
    {
        return [...self::startTyped(), 'idempotencyKey' => self::KEY, CreateSession::PROGRAM_KEY => self::PROGRAM_KEY, 'programId' => 'new',
            'name' => 'Open night', 'description' => 'Bring a project.', 'categoryIds' => [self::CATEGORY], 'whoCanCome' => ['audience' => 'everyone'], 'agreementsAsked' => '1',
            'pricingLevels' => [['memberPrice' => '0', 'nonmemberPrice' => '5']], 'seats' => '30',
            'private' => '0', 'note' => 'Doors at six.', 'registration' => 'here', 'session' => ['followsOrganizationSettings' => '1']];
    }

    /**
     * The fields of a new program as New session draws them.
     *
     * @param  string  $html  The page.
     */
    private static function newProgramFields(string $html): Element
    {
        $fields = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="newProgramFields"]');
        self::assertNotNull($fields, 'The page draws the new program\'s fields.');

        return $fields;
    }

    /**
     * What Create sends as New session draws it: every field of the form that is not disabled, a box or a
     * choice only where it is checked, a select's chosen option and a text area's text. A repeater's template
     * holds no field the form sends.
     *
     * @param  string  $html  The page.
     * @return array<string, mixed>
     */
    private static function newAsDrawn(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="eventForm"]');
        self::assertNotNull($form, 'The page draws the form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input, select, textarea') as $field) {
            $type = $field->getAttribute('type') ?? 'text';
            if (! $field->hasAttribute('name') || $field->hasAttribute('disabled') || $field->closest('fieldset[disabled]') !== null || $field->closest('template') !== null
                || in_array($type, ['file', 'submit'], true) || (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked'))) {
                continue;
            }
            $value = match ($field->tagName) {
                'TEXTAREA' => (string) $field->textContent,
                'SELECT' => (string) (($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') ?? ''),
                default => (string) ($field->getAttribute('value') ?? ''),
            };
            $pairs[] = rawurlencode((string) $field->getAttribute('name')).'='.rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);

        /** @var array<string, mixed> $fields Each field by its name, nested as PHP reads a form. */
        return $fields;
    }

    /**
     * The note drawn as typed, with the refusal at its field.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @param  string  $words  The refusal's words.
     */
    private static function assertNoteKept(TestResponse $page, string $words): void
    {
        $page->assertSee('Bring gloves.</textarea>', false)->assertSee($words);
    }
}
