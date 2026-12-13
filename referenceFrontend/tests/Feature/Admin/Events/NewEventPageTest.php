<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\InPlace;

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
        foreach (['eventDetailsSection', 'eventDateSection', 'eventAttendSection', 'eventRegistrationSection', 'eventLinksSection'] as $section) {
            $this->assertStringContainsString('id="'.$section.'"', $html, $section);
        }
        foreach (['sectionAccess', 'sectionPay', 'sectionPeople', 'eventLinksGroup', 'itemsCard', 'eventRanges', 'eventNotices', 'linksCard'] as $absent) {
            $this->assertStringNotContainsString('"'.$absent.'"', $html, "{$absent} is not drawn: making an event sends none of it.");
        }
        $this->assertStringContainsString('data-testid="newEventLine">', $html);
        $this->assertStringContainsString('It is created as a draft, which nobody else sees until it is published.', $html);
        $this->assertStringContainsString('name="meetings[0][startsAt]"', $html);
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
        $this->assertStringContainsString('Starting from Open night: what you leave empty is taken from it, all but its meetings.', $html);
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
        $this->assertStringNotContainsString('id="eventLinksSection"', $html, 'A private use of an area is posted nowhere.');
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

        $this->post('/admin/events', ['idempotencyKey' => self::KEY, 'courseId' => self::COURSE, 'course' => self::COURSE, 'note' => 'Bring gloves.'])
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
