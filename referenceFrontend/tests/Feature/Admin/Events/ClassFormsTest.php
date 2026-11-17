<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The event forms where a class follows its course (docs/design.md EVT-1, EVT-15, EVT-29, R570): a
 * class's form draws its course's prices, materials fee, seats and duration read only, from readCourse,
 * with a link to the course, and sends none of them; New event hides its own price and seat fields while
 * a course is chosen; Edit shows the event's location and leads to the form that changes it; and the
 * first meeting is asked as "Date and time".
 */
final class ClassFormsTest extends EventsScreenTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    public function test_a_classs_edit_form_draws_its_courses_prices_and_seats_read_only_from_one_read_of_the_course(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed());
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 200, [...self::course(self::COURSE, 'Sample course'), 'materialsFee' => ['amount' => 1250, 'currency' => 'USD'], 'seats' => null, 'nonmemberPrice' => null]);

        $page = $this->get('/admin/events/'.self::EVENT.'/edit');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['data-testid="classPricesAndSeats"', 'A member&#039;s price', '20.00', 'A nonmember&#039;s price', 'Not set', 'Materials fee', '12.50', 'Seats', 'No limit', 'Duration of a meeting', '2 hours'], false);
        $page->assertSee('They are set on the course, for every class of it. <a href="http://localhost/admin/courses/'.self::COURSE.'">Edit them on the course</a>.', false);
        $page->assertSee('data-mh-shown-when="courseId:'.self::COURSE.'"', false)->assertSee('name="guestLimit"', false);
        $page->assertDontSee('data-testid="ownPricesAndSeats"', false)->assertDontSee('name="prices[member]"', false)->assertDontSee('name="seats"', false);
        $this->assertSame(
            ['/api/v1/managedEvents/'.self::EVENT, '/api/v1/courses/'.self::COURSE, '/api/v1/eventCategories', '/api/v1/courses', '/api/v1/tokens/current'],
            array_column($this->api->callsBesideTheOrganization(), 'path'),
            'The class\'s form reads its course once, beside what it read before.',
        );
    }

    public function test_a_course_the_api_does_not_answer_is_drawn_as_its_refusal_in_place_of_its_prices(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed());
        $this->api->answer('GET', '/api/v1/courses/'.self::COURSE, 404, A::refusal('notFound', 'There is no such course.'));

        $page = $this->get('/admin/events/'.self::EVENT.'/edit')->assertOk();

        $page->assertSee('There is no such course.')->assertDontSee('Edit them on the course')->assertDontSee('name="prices[member]"', false);
    }

    public function test_schedule_a_class_draws_the_courses_prices_read_only_and_hides_its_own_fields_while_a_course_is_chosen(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->scriptChoices();

        $page = $this->get('/admin/events/new?course='.self::COURSE);

        self::assertAdminPage($page);
        $page->assertSee('value="'.self::COURSE.'" selected', false);
        $page->assertSee('data-testid="classPricesAndSeats" data-mh-shown-when="courseId:'.self::COURSE.'"', false)->assertSee('Edit them on the course</a>', false);
        $page->assertSee('data-testid="ownPricesAndSeats" data-mh-shown-when="courseId:none"', false)->assertSee('name="prices[member]"', false);
        $page->assertDontSee('it is the course&#039;s', false)->assertDontSee('they are then its own');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/courses/'.self::COURSE));
    }

    public function test_new_event_with_no_course_chosen_reads_no_course_and_shows_its_own_fields_for_a_general_event(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->scriptChoices();

        $page = $this->get('/admin/events/new')->assertOk();

        $page->assertDontSee('data-testid="classPricesAndSeats"', false)->assertSee('data-testid="ownPricesAndSeats" data-mh-shown-when="courseId:none"', false);
        $page->assertSee('Each before tax, in USD. Give zero where it is free.')->assertSee('Empty is no limit.')->assertDontSee('Left empty, it is the course');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/courses/'.self::COURSE));
    }

    public function test_duplicate_of_a_class_draws_its_courses_prices_while_its_course_is_kept(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed());

        $page = $this->get('/admin/events/new?from='.self::EVENT)->assertOk();

        $page->assertSee('data-testid="classPricesAndSeats" data-mh-shown-when="courseId: '.self::COURSE.'"', false);
        $page->assertSee('data-testid="ownPricesAndSeats" data-mh-shown-when="courseId:none"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/courses/'.self::COURSE));
    }

    public function test_a_class_is_sent_none_of_the_prices_and_seats_typed_with_script_off_and_a_general_event_is(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->api->answer('POST', '/api/v1/events', 201, self::managed());
        $typed = ['idempotencyKey' => self::KEY, 'registration' => 'here', 'prices' => ['member' => '5', 'nonmember' => '10', 'materialsFee' => '2'], 'seats' => '8', 'guestLimit' => '1'];

        $this->post('/admin/events', [...$typed, 'courseId' => self::COURSE])->assertRedirect();
        $this->post('/admin/events', [...$typed, 'courseId' => '', 'type' => 'class', 'fromEventId' => self::EVENT])->assertRedirect();
        $this->post('/admin/events', [...$typed, 'courseId' => 'none', 'title' => 'Open night'])->assertRedirect();

        $bodies = array_column($this->api->callsTo('POST', '/api/v1/events'), 'body');
        $this->assertSame(['courseId' => self::COURSE, 'registration' => 'here', 'guestLimit' => 1], $bodies[0]);
        $this->assertSame(['registration' => 'here', 'guestLimit' => 1, 'fromEventId' => self::EVENT], $bodies[1]);
        $this->assertIsArray($bodies[2]);
        $this->assertSame(8, $bodies[2]['seats'] ?? null);
        $this->assertSame(['member' => ['amount' => 500, 'currency' => 'USD'], 'nonmember' => ['amount' => 1000, 'currency' => 'USD'], 'materialsFee' => ['amount' => 200, 'currency' => 'USD']], $bodies[2]['prices'] ?? null);
    }

    public function test_a_class_made_general_on_edit_is_sent_none_of_the_prices_and_seats(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $drawn = ['courseId' => self::COURSE, 'registration' => 'here', 'note' => ''];

        $this->patch('/admin/events/'.self::EVENT, [...$drawn, 'courseId' => 'none', 'type' => 'class', 'prices' => ['member' => '5'], 'seats' => '8', 'drawn' => $drawn])->assertRedirect();

        $body = $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[0]['body'];
        $this->assertIsArray($body);
        $this->assertNull($body['courseId']);
        $this->assertArrayNotHasKey('prices', $body);
        $this->assertArrayNotHasKey('seats', $body);
    }

    public function test_a_refusal_of_the_server_comes_back_to_the_new_event_form_in_its_own_words(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->scriptChoices();
        $words = 'A class takes its prices and seats from its course. Set them on the course.';
        $this->api->answer('POST', '/api/v1/events', 422, self::refused('setOnTheCourse', $words, ['seats' => $words]));

        $this->post('/admin/events', ['idempotencyKey' => self::KEY, 'courseId' => self::COURSE])->assertRedirect('http://localhost/admin/events/new');

        $this->get('/admin/events/new')->assertOk()->assertSee($words);
    }

    public function test_edit_shows_the_location_and_change_the_location_opens_the_times_form(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed());

        $page = $this->get('/admin/events/'.self::EVENT.'/edit')->assertOk();

        $html = (string) $page->getContent();
        $this->assertLessThan(strpos($html, 'name="courseId"'), strpos($html, 'data-testid="eventLocation"'), 'The location is at the top, above the fields.');
        $page->assertSee('<span class="form-label d-block">Location</span>', false)->assertSee('<span data-testid="eventLocationWords">Area one</span>', false);
        $page->assertSee('<a href="http://localhost/admin/events/'.self::EVENT.'/meetings" data-mh-modal data-testid="changeLocation">Change the location</a>', false);
        $page->assertDontSee('Its times and its location are changed with Times and location.');
    }

    public function test_a_published_events_change_the_location_opens_the_move_and_one_that_is_over_has_no_link(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->scriptChoices();
        $published = self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]);
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, $published);
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, $published);
        $this->api->answer('GET', '/api/v1/managedEvents/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-9 days')], ['over' => true, 'place' => null]));

        $edit = $this->get('/admin/events/'.self::EVENT.'/edit')->assertOk();
        $move = $this->get('/admin/events/'.self::EVENT.'/meetings')->assertOk();
        $over = $this->get('/admin/events/'.self::EVENT.'/edit')->assertOk();

        $edit->assertSee('data-testid="changeLocation">Change the location</a>', false);
        $move->assertSee('Move the event');
        $over->assertSee('<span data-testid="eventLocationWords">No location yet</span>', false)->assertDontSee('data-testid="changeLocation"', false);
    }

    public function test_new_event_asks_the_date_and_time_with_its_hints(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->scriptChoices();

        $page = $this->get('/admin/events/new')->assertOk();

        $page->assertSeeInOrder([
            '<legend class="form-label">Date and time</legend>',
            'More dates, and repeats, are added from the event&#039;s page once it is created.',
            '>Starts</label>', '>Ends</label>',
            'For a class, leave it empty to use the course&#039;s duration.',
        ], false);
        $page->assertDontSee('The first meeting')->assertDontSee('Typed where');
    }

    public function test_no_view_says_where_the_organization_is(): void
    {
        $found = [];
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));
        foreach ($views as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && preg_match('/where\s+the\s+organization\s+is/i', (string) file_get_contents($file->getPathname())) === 1) {
                $found[] = $file->getFilename();
            }
        }

        $this->assertSame([], $found, 'No view says "where the organization is".');
    }
}
