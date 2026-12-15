<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\PricingLevelAnswers;

/**
 * The event forms where a class follows its course (docs/design.md EVT-1, EVT-15, EVT-29, R570): a
 * class's form draws its course's prices, materials fee, seats and duration read only, from readCourse,
 * with a link to the course, and sends none of them; a class's form asks none of what is its course's,
 * and New event hides a general event's own facts, prices and seats while a course is chosen; and its
 * start and end are asked as "Date and time".
 */
final class ClassFormsTest extends EventsScreenTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    public function test_a_classs_page_draws_its_courses_prices_and_seats_read_only_from_one_read_of_the_course_in_its_rounds(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        // A class that follows its course is answered its course's levels, seats and duration.
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([], ['seats' => ['limit' => null, 'left' => null, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null], 'pricingLevels' => PricingLevelAnswers::one(['amount' => 2000, 'currency' => 'USD'], null, ['amount' => 1250, 'currency' => 'USD'])]));
        $this->api->respond('GET', '/api/v1/courses/'.self::COURSE, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::course(self::COURSE, 'Sample course'), 'pricingLevels' => PricingLevelAnswers::one(['amount' => 2000, 'currency' => 'USD'], null, ['amount' => 1250, 'currency' => 'USD'])]);

        $page = $this->get('/admin/events/'.self::EVENT);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['data-testid="classPricesAndSeats"', 'A member&#039;s price', '20.00', 'A nonmember&#039;s price', 'Not set', 'Materials fee', '12.50', 'Seats', 'No limit', 'Length of class', '2 hours'], false);
        $page->assertSee('They are set on the course, for every class of it. <a href="http://localhost/admin/courses/'.self::COURSE.'">Open the course</a>.', false);
        $page->assertSee('data-mh-shown-when="courseId:'.self::COURSE.'"', false)->assertSee('name="guestLimit"', false);
        $page->assertDontSee('data-testid="ownPricesAndSeats"', false)->assertDontSee('name="pricingLevels[', false)->assertDontSee('name="seats"', false);
        $this->assertSame(
            ['/api/v1/tokens/current', '/api/v1/events/'.self::EVENT, '/api/v1/courses/'.self::COURSE, '/api/v1/eventCategories', '/api/v1/courses', '/api/v1/eventAreas', '/api/v1/eventPublishers', '/api/v1/events/'.self::EVENT.'/checkInTablets'],
            array_column($this->api->callsBesideTheOrganization(), 'path'),
            'The class\'s page reads its course once, and nothing about the event before the event.',
        );
        $this->assertSame([['readOrganization', 'readEvent'], ['readCourse', 'listEventCategories', 'listCourses', 'listEventAreas', 'listEventPublishers', 'listEventCheckInTablets']], $this->api->sentTogether, 'The event with the organization; once the event is read, what its fields and its cards need goes together, in one round.');
    }

    public function test_a_class_draws_what_it_runs_at_from_its_own_read_with_which_level_is_sold_out(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $levels = static fn (int $laptop, bool $soldOut): array => [
            PricingLevelAnswers::level(PricingLevelAnswers::ID, 'Standard', ['amount' => 2000, 'currency' => 'USD'], null, null, ['limit' => 4, 'soldOut' => false]),
            PricingLevelAnswers::level('LevelLevelLevelLevel02', 'Bring a laptop', ['amount' => $laptop, 'currency' => 'USD'], null, null, ['limit' => 2, 'soldOut' => $soldOut]),
        ];
        // A class that is over answers what it recorded; its course has changed since.
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['over' => true, 'recordedAt' => self::at('-1 hour')], ['pricingLevels' => $levels(2500, true)]));
        $this->api->respond('GET', '/api/v1/courses/'.self::COURSE, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::course(self::COURSE, 'Sample course'), 'pricingLevels' => $levels(3000, false)]);

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSeeInOrder(['data-testid="classPricesAndSeats"', 'Bring a laptop', '25.00', 'data-testid="pricingLevelsSoldOut">Sold out: Bring a laptop.', 'They are set on the course'], false);
        $page->assertDontSee('30.00');
    }

    public function test_a_course_the_api_does_not_answer_is_drawn_as_its_refusal_in_place_of_its_prices(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->respond('GET', '/api/v1/courses/'.self::COURSE, 404, A::refusal('notFound', 'There is no such course.'));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSee('There is no such course.')->assertDontSee('data-testid="classPricesAndSeats-course"', false)->assertDontSee('name="pricingLevels[', false);
    }

    public function test_schedule_a_class_shows_the_courses_facts_prices_and_seats_read_only_and_asks_none_of_them(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('GET', '/api/v1/courses/'.self::COURSE, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::course(self::COURSE, 'Sample course'), 'description' => "What the course teaches.\n", 'categories' => [['id' => self::CATEGORY, 'etag' => '"r2a5c3bc58f0d08a33370f33289c032d8"', 'name' => 'Sample category']]]);
        $this->scriptChoices();

        $page = $this->get('/admin/events/new?course='.self::COURSE);

        self::assertAdminPage($page);
        $page->assertDontSee('id="event-courseId"', false)->assertDontSee('None: a general event');
        $page->assertSee('<input type="hidden" name="courseId" value="'.self::COURSE.'">', false);
        $page->assertSee('<p class="mb-0">A class of <a href="http://localhost/admin/courses/'.self::COURSE.'">Sample course</a>.</p>', false);
        $page->assertSeeInOrder(['data-testid="classCourseFacts">', '<strong>Sample course</strong>', 'What the course teaches.', 'Categories: Sample category.', 'Edit it on the course</a>'], false);
        $page->assertSee('data-testid="classPricesAndSeats">', false)->assertDontSee('data-mh-shown-when="courseId', false)->assertDontSee('data-testid="courseFactsLine"', false)->assertSee('They are set on the course, for every class of it. <a href="http://localhost/admin/courses/'.self::COURSE.'">Open the course</a>.', false);
        foreach (['name="title"', 'name="description"', 'name="categoryIds[]"', 'name="whoCanCome[audience]"', 'name="agreementsAsked"', 'name="pricingLevels[', 'name="seats"', 'data-testid="generalFacts"', 'data-testid="ownPricesAndSeats"'] as $asked) {
            $page->assertDontSee($asked, false);
        }
        $page->assertSee('name="guestLimit"', false)->assertSee('name="note"', false)->assertSee('name="registration"', false)->assertSee('name="private"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/courses/'.self::COURSE));
    }

    public function test_new_event_marks_the_courses_facts_so_a_chosen_course_hides_them_with_one_line_in_their_place(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptChoices();

        $page = $this->get('/admin/events/new')->assertOk();

        $page->assertSeeInOrder([
            'name="courseId"',
            '<p class="form-hint mb-3" data-testid="courseFactsLine" data-mh-shown-when="courseId:'.self::COURSE.'" hidden>Its name, description, categories, who can attend, prices, length and seats are the course&#039;s.</p>',
            '<div data-testid="generalFacts" data-mh-shown-when="courseId:none">', 'name="title"', 'name="description"', 'name="categoryIds[]"', 'name="whoCanCome[audience]"', 'name="agreementsAsked"',
            'data-testid="ownPricesAndSeats" data-mh-shown-when="courseId:none"', 'name="seats"', 'name="pricingLevels[__place__][memberPrice]"', 'name="pricingLevels[__place__][nonmemberPrice]"', 'name="pricingLevels[__place__][materialsFee]"',
        ], false);
        $page->assertDontSee('data-testid="classCourseFacts"', false)->assertDontSee('data-testid="classPricesAndSeats"', false);
        $page->assertSee('Pricing levels and seats, in USD')->assertSee('No limit')->assertDontSee('Left empty, it is the course');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/courses/'.self::COURSE));
    }

    public function test_duplicate_of_a_class_shows_its_courses_facts_and_prices_while_its_course_is_kept_and_asks_none_of_them(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $page = $this->get('/admin/events/new?from='.self::EVENT)->assertOk();

        $page->assertDontSee('<select class="form-select" id="event-courseId"', false)->assertSee('<input type="hidden" name="courseId" value="'.self::COURSE.'">', false);
        $page->assertSee('data-testid="classCourseFacts">', false)->assertSee('data-testid="classPricesAndSeats">', false);
        $page->assertDontSee('data-testid="ownPricesAndSeats"', false)->assertDontSee('name="title"', false)->assertDontSee('name="pricingLevels[', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/courses/'.self::COURSE));
    }

    public function test_new_event_alone_offers_the_course_select(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptChoices();

        $this->get('/admin/events/new')->assertOk()
            ->assertSee('<select class="form-select" id="event-courseId" name="courseId"', false)
            ->assertSee('None: a general event')->assertDontSee('data-testid="courseKnown"', false);
    }

    public function test_a_class_scheduled_or_chosen_is_sent_none_of_its_courses_facts_whatever_was_typed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());
        $typed = [
            'idempotencyKey' => self::KEY, 'courseId' => self::COURSE, 'registration' => 'here', 'title' => 'Typed first', 'description' => 'Typed too.',
            'categoryIds' => [self::CATEGORY], 'whoCanCome' => ['audience' => 'members'], 'agreementsAsked' => '0',
            'pricingLevels' => [['memberPrice' => '5', 'nonmemberPrice' => '10', 'materialsFee' => '2']], 'seats' => '8', 'guestLimit' => '1', 'note' => 'Bring a pencil.',
        ];

        $this->post('/admin/events', [...self::startTyped(), ...$typed])->assertRedirect();
        $this->post('/admin/events', [...self::startTyped(), ...$typed, 'type' => 'class', 'fromEventId' => self::EVENT])->assertRedirect();

        $bodies = array_column($this->api->callsTo('POST', '/api/v1/events'), 'body');
        $this->assertSame(['startsAt' => self::newStart(), 'courseId' => self::COURSE, 'note' => 'Bring a pencil.', 'registration' => 'here', 'guestLimit' => 1], $bodies[0]);
        $this->assertSame(['startsAt' => self::newStart(), 'courseId' => self::COURSE, 'note' => 'Bring a pencil.', 'registration' => 'here', 'guestLimit' => 1, 'fromEventId' => self::EVENT], $bodies[1]);
    }

    public function test_a_new_class_starts_from_its_courses_terms_in_hours_or_days_and_sends_the_three_typed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('GET', '/api/v1/courses/'.self::COURSE, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::course(self::COURSE, 'Sample course'), 'cancelHoursBefore' => 48, 'cancellationFeePercent' => 75, 'registrationClosesHoursBefore' => 5]);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());

        $page = $this->get('/admin/events/new?course='.self::COURSE);
        $this->post('/admin/events', [...self::startTyped(),
            'idempotencyKey' => self::KEY, 'courseId' => self::COURSE, 'registration' => 'here',
            'registrationClosesHoursBefore' => ['amount' => '5', 'unit' => 'hours'], 'cancelHoursBefore' => ['amount' => '3', 'unit' => 'days'], 'cancellationFeePercent' => '75',
            'followsOrganizationSettings' => '0',
        ])->assertRedirect();

        $page->assertSeeInOrder(['Registration and cancellation', 'Starts as the course&#039;s; this class keeps its own.', 'Before the class starts', 'Registration closes', 'Cancel for a full refund', 'Cancellation fee after deadline'], false);
        $page->assertDontSee('Switch pricing level')->assertDontSee('name="keepsMaterialsFee"', false);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#name="registrationClosesHoursBefore\[amount\]"\s+value="5"#', $html);
        $this->assertMatchesRegularExpression('#name="cancelHoursBefore\[amount\]"\s+value="2"#', $html);
        $this->assertMatchesRegularExpression('#<option value="days" selected(="")?>days</option>#', $html);
        $this->assertDoesNotMatchRegularExpression('#name="followsOrganizationSettings"[^>]*checked#', $html, 'A course that states its own starts its class off the settings.');
        $body = $this->api->callsTo('POST', '/api/v1/events')[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame([5, 72, 75], [$body['registrationClosesHoursBefore'] ?? null, $body['cancelHoursBefore'] ?? null, $body['cancellationFeePercent'] ?? null]);
    }

    public function test_a_new_class_of_a_course_that_follows_the_settings_follows_them_and_sends_each_of_the_three_as_null(): void
    {
        $this->holding(PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventAreaView, PermissionKey::SystemSettingView);
        $this->api->respond('GET', '/api/v1/courses/'.self::COURSE, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::course(self::COURSE, 'Sample course')]);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());

        $html = (string) $this->get('/admin/events/new?course='.self::COURSE)->getContent();
        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'courseId' => self::COURSE, 'registration' => 'here', 'followsOrganizationSettings' => '1'])->assertRedirect();

        $this->assertMatchesRegularExpression('#name="followsOrganizationSettings"[^>]*checked#', $html);
        $this->assertMatchesRegularExpression('#name="cancelHoursBefore\[amount\]"\s+value="1"#', $html, 'The setting, a day, is shown in its row.');
        $this->assertSame(3, substr_count($html, 'data-mh-enabled-when="followsOrganizationSettings:" disabled'), 'The three rows are disabled while it follows.');
        $body = $this->api->callsTo('POST', '/api/v1/events')[0]['body'];
        $this->assertIsArray($body);
        $this->assertEqualsCanonicalizing(['registrationClosesHoursBefore' => null, 'cancelHoursBefore' => null, 'cancellationFeePercent' => null], array_intersect_key($body, array_flip(['registrationClosesHoursBefore', 'cancelHoursBefore', 'cancellationFeePercent'])), 'Each is sent as null, so the class follows the settings and takes none as its own.');
    }

    public function test_a_classs_form_follows_the_settings_where_its_read_leaves_its_terms_out_and_is_its_own_where_it_states_them(): void
    {
        $this->holding(PermissionKey::EventsEventEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::SystemSettingView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/courses/'.self::COURSE, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::course(self::COURSE, 'Sample course')]);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([], ['cancelHoursBefore' => 48, 'terms' => ['cancelHoursBefore' => 48, 'cancellationFeePercent' => 100, 'fullRefundUntil' => null, 'registrationClosesAt' => null, 'registrationClosesHoursBefore' => 0]]));

        $follows = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $own = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#name="followsOrganizationSettings"[^>]*checked#', $follows, 'A read that leaves the three out is a class that follows the settings.');
        $this->assertSame(3, substr_count($follows, 'data-mh-enabled-when="followsOrganizationSettings:" disabled'));
        $this->assertMatchesRegularExpression('#name="cancelHoursBefore\[amount\]"\s+value="1"#', $follows, 'The setting, a day, is shown in its row.');
        $this->assertDoesNotMatchRegularExpression('#name="followsOrganizationSettings"[^>]*checked#', $own);
        $this->assertSame(0, substr_count($own, 'data-mh-enabled-when="followsOrganizationSettings:" disabled'));
        $this->assertMatchesRegularExpression('#name="cancelHoursBefore\[amount\]"\s+value="2"#', $own);
    }

    public function test_a_new_classs_when_a_seat_frees_follows_the_organizations_way_and_is_sent_its_own_once_switched_off(): void
    {
        $this->holding(PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventAreaView);
        $this->api->respond('GET', '/api/v1/courses/'.self::COURSE, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::course(self::COURSE, 'Sample course')]);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());

        $html = (string) $this->get('/admin/events/new?course='.self::COURSE)->getContent();
        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'courseId' => self::COURSE, 'registration' => 'here', 'waitlistFollowsOrganizationSettings' => '0', 'waitlistMode' => 'inTurn'])->assertRedirect();

        $this->assertMatchesRegularExpression('#name="waitlistFollowsOrganizationSettings"[^>]*checked#', $html);
        $this->assertStringContainsString('Set on the Event settings page; switch it off to set this class\'s own. Guests are always this class\'s own.', $html);
        $this->assertSame('inTurn', $this->api->callsTo('POST', '/api/v1/events')[0]['body']['waitlistMode'] ?? null, 'Switched off, the class states its own way.');
    }

    public function test_a_general_event_is_still_sent_its_own_facts(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());

        $this->post('/admin/events', [...self::startTyped(),
            'idempotencyKey' => self::KEY, 'courseId' => 'none', 'registration' => 'here', 'title' => 'Open night', 'description' => 'Come and make.',
            'categoryIds' => [self::CATEGORY], 'whoCanCome' => ['audience' => 'members'], 'agreementsAsked' => '0', 'pricingLevels' => [['memberPrice' => '5', 'materialsFee' => '2']], 'seats' => '8',
        ])->assertRedirect();

        $body = $this->api->callsTo('POST', '/api/v1/events')[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame(['Open night', 'Come and make.', [self::CATEGORY], false, 8], [$body['title'] ?? null, $body['description'] ?? null, $body['categoryIds'] ?? null, $body['agreementsAsked'] ?? null, $body['seats'] ?? null]);
        $this->assertSame('members', $body['whoCanCome']['audience'] ?? null);
        $this->assertSame([['memberPrice' => ['amount' => 500, 'currency' => 'USD'], 'materialsFee' => ['amount' => 200, 'currency' => 'USD']]], $body['pricingLevels'] ?? null);
    }

    public function test_a_class_is_sent_none_of_the_prices_and_seats_typed_with_script_off_and_a_general_event_is(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());
        $typed = ['idempotencyKey' => self::KEY, 'registration' => 'here', 'pricingLevels' => [['memberPrice' => '5', 'nonmemberPrice' => '10', 'materialsFee' => '2']], 'seats' => '8', 'guestLimit' => '1'];

        $this->post('/admin/events', [...self::startTyped(), ...$typed, 'courseId' => self::COURSE])->assertRedirect();
        $this->post('/admin/events', [...self::startTyped(), ...$typed, 'courseId' => '', 'type' => 'class', 'fromEventId' => self::EVENT])->assertRedirect();
        $this->post('/admin/events', [...self::startTyped(), ...$typed, 'courseId' => 'none', 'title' => 'Open night'])->assertRedirect();

        $bodies = array_column($this->api->callsTo('POST', '/api/v1/events'), 'body');
        $this->assertSame(['startsAt' => self::newStart(), 'courseId' => self::COURSE, 'registration' => 'here', 'guestLimit' => 1], $bodies[0]);
        $this->assertSame(['startsAt' => self::newStart(), 'registration' => 'here', 'guestLimit' => 1, 'fromEventId' => self::EVENT], $bodies[1]);
        $this->assertIsArray($bodies[2]);
        $this->assertSame(8, $bodies[2]['seats'] ?? null);
        $this->assertSame([['memberPrice' => ['amount' => 500, 'currency' => 'USD'], 'nonmemberPrice' => ['amount' => 1000, 'currency' => 'USD'], 'materialsFee' => ['amount' => 200, 'currency' => 'USD']]], $bodies[2]['pricingLevels'] ?? null);
    }

    public function test_a_class_made_general_on_edit_is_sent_none_of_the_prices_and_seats(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $drawn = ['courseId' => self::COURSE, 'registration' => 'here', 'note' => ''];

        $this->patch('/admin/events/'.self::EVENT, ['etag' => self::EVENT_TAG, ...$drawn, 'courseId' => 'none', 'type' => 'class', 'pricingLevels' => [['memberPrice' => '5']], 'seats' => '8', 'drawn' => $drawn])->assertRedirect();

        $body = $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[0]['body'];
        $this->assertIsArray($body);
        $this->assertNull($body['courseId']);
        $this->assertArrayNotHasKey('pricingLevels', $body);
        $this->assertArrayNotHasKey('seats', $body);
    }

    public function test_a_refusal_of_the_server_comes_back_to_the_new_event_form_in_its_own_words(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptChoices();
        $words = 'A class takes its prices and seats from its course. Set them on the course.';
        $this->api->respond('POST', '/api/v1/events', 422, self::refused('setOnTheCourse', $words, ['seats' => $words]));

        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'courseId' => self::COURSE])->assertRedirect('http://localhost/admin/events/new');

        $this->get('/admin/events/new')->assertOk()->assertSee($words);
    }

    public function test_new_event_asks_the_date_and_time_with_its_hints_and_how_it_repeats_under_them(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptChoices();

        $page = $this->get('/admin/events/new')->assertOk();

        $page->assertSeeInOrder([
            '<legend class="form-label visually-hidden">Date and time</legend>',
            '>Starts</label>', '>Ends</label>',
            'For a class, leave it empty to use the length of its course.',
            '>Repeat</label>', '<option value="" selected>Does not repeat</option>',
            '</fieldset>',
        ], false);
        $page->assertDontSee('More dates, and repeats');
        $page->assertDontSee('Typed where');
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
