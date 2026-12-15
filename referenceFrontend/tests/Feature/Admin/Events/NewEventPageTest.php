<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\CreateEvent;
use App\Support\Kit\NoPermission;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers;

/**
 * The page that makes an event (docs/design.md W-39, W-54, D317), drawn by the event's own view with no
 * event, with the client faked: New event, Duplicate, Book an area and Schedule a class, each under the record
 * head with its title, its button, Back alone to where it leads, and neither More nor Discard; the sections a
 * new event sends, and none it does not; every field and the button drawn disabled for a person who may not
 * make an event; and a refusal coming back to the page it was sent from, at its field, with what was typed.
 */
final class NewEventPageTest extends EventsScreenTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** What an admin who makes events holds. */
    private const array MAKER = [PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventPublisherEdit];

    public function test_new_event_is_a_page_under_the_record_head_with_create_and_back_alone_to_events(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/events/new')->assertOk()->getContent();

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('<h1 class="page-title">New event</h1>', $head);
        $this->assertStringContainsString('data-testid="save">Create</button>', $head, 'Create, which can be pressed from the start.');
        $this->assertStringContainsString('href="http://localhost/admin/events" title="Back to Events" data-testid="back"', $head);
        $this->assertStringNotContainsString('data-testid="more"', $head, 'No More.');
        $this->assertStringNotContainsString('data-testid="discard"', $head, 'No Discard.');
        $this->assertStringContainsString('action="http://localhost/admin/events"', $html);
        $this->assertMatchesRegularExpression('#<form id="eventForm"[^>]*data-mh-page[^>]*data-testid="eventForm"#', $html, 'Its answer is another address, so it is sent as a page.');
        foreach (['eventDetailsSection', 'eventDateSection', 'eventAttendSection', 'eventRegistrationSection', 'eventAccessSection', 'eventLinksSection', 'eventPeopleSection'] as $section) {
            $this->assertStringContainsString('id="'.$section.'"', $html, $section);
        }
        foreach (['sectionPay', 'eventRanges', 'eventNotices', 'registrations', 'waitlist'] as $absent) {
            $this->assertStringNotContainsString('"'.$absent.'"', $html, "{$absent} is not drawn: it is of an event that exists.");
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
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published'], ['course' => null, 'title' => 'Open night', 'pricingLevels' => []]));

        $html = (string) $this->get('/admin/events/new?from='.self::EVENT)->assertOk()->getContent();

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('<h1 class="page-title">Duplicate the event</h1>', $head);
        $this->assertStringContainsString('data-testid="save">Create</button>', $head);
        $this->assertStringContainsString('href="http://localhost/admin/events/'.self::EVENT.'" title="Back to Open night" data-testid="back"', $head);
        $this->assertStringContainsString('Starting from Open night: what you leave empty is taken from it, all but its date and time.', $html);
        $this->assertStringContainsString('name="fromEventId" value="'.self::EVENT.'"', $html);
    }

    public function test_book_an_area_says_book_the_area_and_posts_nowhere(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/events/new?hold=1')->assertOk()->getContent();

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('<h1 class="page-title">Book an area</h1>', $head);
        $this->assertStringContainsString('data-testid="save">Book the area</button>', $head);
        $this->assertStringContainsString('href="http://localhost/admin/events" title="Back to Events" data-testid="back"', $head);
        $this->assertStringNotContainsString('data-testid="postingCard"', $html, 'A private use of an area is posted nowhere.');
        $this->assertStringContainsString('name="hold" value="1"', $html);
        $this->assertMatchesRegularExpression('#name="private" value="1" checked[^>]*>#', $html);
    }

    public function test_schedule_a_class_draws_its_course_as_words_and_back_leads_to_the_course(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/events/new?course='.self::COURSE)->assertOk()->getContent();

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('<h1 class="page-title">New event</h1>', $head);
        $this->assertStringContainsString('href="http://localhost/admin/courses/'.self::COURSE.'" title="Back to Sample course" data-testid="back"', $head);
        $this->assertStringContainsString('data-testid="courseKnown"', $html, 'Its course as words.');
        $this->assertStringContainsString('name="course" value="'.self::COURSE.'"', $html);
    }

    public function test_a_new_event_asks_its_access_links_store_items_and_instructors_and_create_sends_them_and_sets_the_links_and_instructors(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsEventTextEdit, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView, PermissionKey::MembersItemCreate, PermissionKey::MembersItemEdit]);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/items', 200, A::list([ItemAnswers::item('kit', 'Starter kit')]));
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/links', 200, self::managed());
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/instructors', 200, self::managed());

        $html = (string) $this->get('/admin/events/new')->assertOk()->getContent();
        foreach (['eventAccessGroup', 'eventLinksGroup', 'listedItems', 'eventInstructorPicks'] as $group) {
            $this->assertStringContainsString('data-testid="'.$group.'"', $html, $group.' is asked on the new event\'s page.');
        }
        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/people"', $html, 'Instructors are searched from the roll.');
        $this->assertSame(1, preg_match('#name="access\[drawn\]" value="([^"]*)"#', $html, $access));
        $this->assertSame(1, preg_match('#name="linksDrawn" value="([^"]*)"#', $html, $links));

        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'courseId' => 'none', 'title' => 'Open night', 'registration' => 'here',
            'access' => ['sent' => '1', 'drawn' => html_entity_decode($access[1] ?? ''), 'areaIds' => [A::id('shop')], 'startsBeforeMinutes' => '15', 'endsAfterMinutes' => '15', 'instructorFirstAtOutsideDoors' => '1'],
            'linksDrawn' => html_entity_decode($links[1] ?? ''), 'links' => [['title' => 'Slides', 'url' => 'https://example.org/slides', 'position' => '']],
            'itemIdsDrawn' => '1', 'itemIdsListed' => '', 'itemIds' => [A::id('kit')],
            'instructorIds' => [A::id('sam')],
        ])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $made = (array) $this->api->callsTo('POST', '/api/v1/events')[0]['body'];
        $this->assertSame(['areaIds' => [A::id('shop')], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []], $made['access'] ?? null, 'Access changed from what was drawn is sent with the event.');
        $this->assertSame([A::id('kit')], $made['itemIds'] ?? null);
        $this->assertSame([['links' => [['title' => 'Slides', 'url' => 'https://example.org/slides']]]], array_column($this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/links'), 'body'));
        $this->assertSame([['personIds' => [A::id('sam')]]], array_column($this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/instructors'), 'body'));
    }

    public function test_a_new_general_event_draws_a_line_for_each_of_the_organizations_age_bands_and_create_sends_them(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());

        $html = (string) $this->get('/admin/events/new')->assertOk()->getContent();
        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'courseId' => 'none', 'title' => 'Open night',
            'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => '0', 'line' => 'notAtAll'], ['fromAge' => '16', 'line' => 'withGuardian'], ['fromAge' => '18', 'line' => 'alone']]],
        ])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        foreach ([0 => '0', 1 => '16', 2 => '18'] as $place => $fromAge) {
            $this->assertStringContainsString('<input type="hidden" name="whoCanCome[ageLines]['.$place.'][fromAge]" value="'.$fromAge.'">', $html);
            $this->assertStringContainsString('name="whoCanCome[ageLines]['.$place.'][line]" value="alone" checked', $html, 'Each band starts on its own.');
        }
        $this->assertStringNotContainsString('until it is created', $html);
        $this->assertSame(['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian'], ['fromAge' => 18, 'line' => 'alone']]],
            ((array) $this->api->callsTo('POST', '/api/v1/events')[0]['body'])['whoCanCome'] ?? null);
    }

    public function test_a_refused_link_after_the_event_is_made_leads_to_its_page_with_the_refusal_and_the_links_typed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventTextEdit);
        $this->scriptChoices();
        $words = 'Give a link a web address that starts with https.';
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['links' => []]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/links', 400, self::refused('invalidArgument', $words, ['links.0.url' => $words]));
        $html = (string) $this->get('/admin/events/new')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#name="linksDrawn" value="([^"]*)"#', $html, $links));

        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'courseId' => 'none', 'title' => 'Open night',
            'linksDrawn' => html_entity_decode($links[1] ?? ''), 'links' => [['title' => 'Slides', 'url' => 'ftp://example.org/slides', 'position' => '']]])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/events'), 'The event is made once.');
        $page->assertSee($words)->assertSee('value="ftp://example.org/slides"', false);
    }

    public function test_a_refused_instructor_after_the_event_is_made_is_named_on_its_page_as_not_added(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventTextEdit);
        $this->scriptChoices();
        $words = 'Only the course\'s instructors teach its classes.';
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/instructors', 422, self::refused('notCourseInstructor', $words, []));

        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'courseId' => 'none', 'title' => 'Open night', 'instructorIds' => [A::id('sam')], 'mhPillNames' => ['instructorIds' => [A::id('sam') => 'Sam Example']]])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSee($words)->assertSee('Not added: Sam Example.');
    }

    public function test_a_course_chosen_on_the_form_offers_that_course_s_instructors_and_with_script_off_show_draws_them(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsCourseInstructorView, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView]);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/events/new')->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/courseInstructors?within='.self::COURSE.'"', $html, 'Each course offered has its line of its instructors.');
        $this->assertMatchesRegularExpression('#data-testid="eventInstructorsOf'.self::COURSE.'"[^>]*hidden#', $html, 'Hidden while no course is chosen.');
        $this->assertStringContainsString('name="'.CreateEvent::SHOW_COURSE.'"', $html);

        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'courseId' => self::COURSE, 'title' => 'Open night', CreateEvent::SHOW_COURSE => '1'])->assertRedirect('http://localhost/admin/events/new');
        $this->scriptChoices();
        $again = (string) $this->get('/admin/events/new')->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/events'), 'Nothing is made.');
        $this->assertDoesNotMatchRegularExpression('#data-testid="eventInstructorsOf'.self::COURSE.'"[^>]*(hidden|disabled)#', $again, 'The course chosen shows its instructors.');
        $this->assertMatchesRegularExpression('#data-testid="eventInstructorsGeneral"[^>]*hidden#', $again);
    }

    public function test_a_new_class_offers_its_course_s_instructors_alone(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsCourseInstructorView]);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/events/new?course='.self::COURSE)->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/courseInstructors?within='.self::COURSE.'"', $html, 'A class\'s instructors are searched among its course\'s.');
        $this->assertStringContainsString('value="add instructorIds instructors '.self::COURSE.'"', $html, 'With script off, Add opens the same search.');
    }

    public function test_the_instructors_are_drawn_with_their_add_disabled_for_a_person_who_may_not_search_the_roll(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/events/new')->assertOk()->getContent();

        $line = substr($html, (int) strpos($html, 'data-testid="eventInstructorPicks"'));
        $line = substr($line, 0, (int) strpos($line, '</fieldset>'));
        $this->assertStringContainsString(NoPermission::WORDS, $line);
        $this->assertMatchesRegularExpression('#<button[^>]*data-mh-pills-add[^>]*disabled#', $line, 'Add an instructor is drawn disabled.');
    }

    public function test_every_field_and_create_are_drawn_disabled_for_a_person_who_may_not_make_an_event(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();

        $page = $this->get('/admin/events/new')->assertOk();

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
        $this->api->respond('POST', '/api/v1/events', 400, self::refused('invalidArgument', $words, ['note' => $words]));

        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'courseId' => self::COURSE, 'course' => self::COURSE, 'note' => 'Bring gloves.'])
            ->assertRedirect('http://localhost/admin/events/new?course='.self::COURSE);
        $page = $this->get('/admin/events/new?course='.self::COURSE)->assertOk();

        self::assertNoteKept($page, $words);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part((string) $page->getContent(), 'eventHead'), 'The head starts with its changes not saved.');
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
