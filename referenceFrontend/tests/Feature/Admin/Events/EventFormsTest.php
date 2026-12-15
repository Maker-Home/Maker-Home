<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\RespondToModal;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The forms that make an event, change it, publish it and cancel it
 * (docs/design.md W-39, W-54, EVT-8, EVT-15): what each draws, what it sends the API, what it
 * leaves for the server to fill, and how a refusal comes back in the server's words on the form.
 */
final class EventFormsTest extends EventsScreenTestCase
{
    /** The key of a form row's id, which names the level the row keeps: a field of the form, no record. */
    private const string ROW_ID = 'id';

    private const string KEY = '0123456789abcdef0123456789abcdef';

    public function test_new_event_is_a_page_under_the_record_head_with_the_choices_the_api_gives(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('GET', '/api/v1/eventAreas', 200, A::list([self::area(self::AREA, 'Area one'), self::area('AreaAreaAreaAreaArea02', 'Wood shop')]));
        $this->scriptChoices();

        $page = $this->get('/admin/events/new');

        self::assertAdminPage($page);
        $page->assertDontSee('data-mh-modal-body', false)->assertSee('data-testid="eventForm"', false)->assertSee('data-testid="recordHead"', false);
        $page->assertSeeInOrder(['>Area one</option>', '>Wood shop</option>'], false)->assertSee('+ Add a category')->assertSee('A class of Sample course')->assertSee('None: a general event');
        $page->assertSee('name="whoCanCome[audience]" value="everyone" checked', false)->assertSee('name="registration" value="here" checked', false);
        $page->assertSee('<legend class="form-label">Registration</legend>', false)->assertSeeInOrder(['Required: people register here', 'Not needed: just show up', 'It is free.'], false)->assertDontSee('On another site');
        $page->assertDontSee('How a person comes')->assertDontSee('Registers here')->assertDontSee('Just comes')->assertDontSee('Signs up elsewhere');
        $page->assertSee('<input type="hidden" name="agreementsAsked" value="1">', false)->assertSee('name="place[type]" value="" checked', false)->assertSee('name="private" value="0" checked', false);
        $page->assertSee('data-mh-shown-when="registration:here"', false)->assertSee('<legend class="form-label">Who can attend</legend>', false)->assertSee('name="note"', false);
        $page->assertSee('value="none" selected', false)->assertDontSee('name="audience"', false);
        $page->assertSee('<script src="/assets/formFits.js?v=', false);
        $page->assertDontSee('name="instructor', false)->assertSee('Cancel for a full refund');
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', (string) $page->getContent());
    }

    public function test_a_list_to_choose_from_that_the_api_refuses_is_offered_empty_beside_its_refusal(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('GET', '/api/v1/eventAreas', 403, A::refusal('permissionMissing', 'You may not see the areas.', [], 'events.event.manage'));
        $this->scriptChoices();

        $page = $this->get('/admin/events/new')->assertOk();

        $page->assertSee('You may not see the areas.')->assertDontSee('>Area one</option>', false)->assertSee('+ Add a category');
    }

    public function test_both_forms_that_place_an_event_ask_the_events_list_of_areas_and_never_the_areas_list(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published']));

        $this->get('/admin/events/new')->assertOk()->assertSee('>Area one</option>', false);
        $this->get('/admin/events/'.self::EVENT)->assertOk()->assertSee('>Area one</option>', false);

        $this->assertSame([['limit' => '200'], ['limit' => '200']], array_map(static fn (array $call): array => $call['query'], $this->api->callsTo('GET', '/api/v1/eventAreas')));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/areas'));
    }

    public function test_book_an_area_is_the_same_form_with_private_and_an_area_chosen(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptChoices();

        $page = $this->get('/admin/events/new?hold=1')->assertOk();

        $page->assertSee('Book the area')->assertSee('only admins see it');
        $page->assertSee('name="private" value="1" checked', false)->assertSee('name="registration" value="none" checked', false);
        $page->assertSee('name="place[type]" value="area" checked', false)->assertSee('name="hold" value="1"', false);
    }

    public function test_start_from_this_one_names_the_event_and_chooses_nothing_so_the_server_fills_it(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $page = $this->get('/admin/events/new?from='.self::EVENT)->assertOk();

        $page->assertSee('Starting from Safety class one')->assertSee('name="fromEventId" value="'.self::EVENT.'"', false);
        $page->assertSee('As in the event it starts from');
        $page->assertSee('data-testid="classCourseFacts"', false)->assertSee('name="type" value="class"', false)->assertDontSee('name="title"', false);
        $page->assertDontSee('value="here" checked', false)->assertDontSee('value="here" checked', false)->assertDontSee('data-testid="agreementsOverride"', false);
    }

    public function test_override_agreements_is_one_tick_unticked_on_a_new_event_that_sends_false_ticked_and_a_refusal_stands_at_it(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptChoices();
        $fresh = (string) $this->get('/admin/events/new')->assertOk()->getContent();
        $tick = substr($fresh, (int) strpos($fresh, 'data-testid="agreementsOverride"'));
        $tick = substr($tick, 0, (int) strpos($tick, '</label>') + 8);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="agreementsAsked" value="1">\s*.*<input[^>]*type="checkbox"[^>]*name="agreementsAsked"[^>]*value="0"#s', $tick, 'A hidden yes, then the tick that sends no.');
        $this->assertDoesNotMatchRegularExpression('#<input[^>]*type="checkbox"[^>]*name="agreementsAsked"[^>]*checked#', $tick, 'Unticked on a new event.');
        $this->assertStringContainsString('Override Agreements, ask for none', $tick);
        $words = 'An event that asks agreements takes no guests.';
        $this->api->respond('POST', '/api/v1/events', 422, self::refused('guestsNotAllowed', $words, ['agreementsAsked' => $words]));

        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'courseId' => 'none', 'title' => 'Open night', 'registration' => 'here', 'agreementsAsked' => '0', 'guestLimit' => '2'])
            ->assertRedirect('http://localhost/admin/events/new');
        $page = $this->get('/admin/events/new')->assertOk();

        $this->assertFalse($this->api->callsTo('POST', '/api/v1/events')[0]['body']['agreementsAsked'] ?? null, 'Ticked, it asks none.');
        $this->assertMatchesRegularExpression('#<input[^>]*type="checkbox"[^>]*name="agreementsAsked"[^>]*value="0"[^>]*checked#', (string) $page->getContent(), 'What was sent is drawn back.');
        $page->assertSeeInOrder(['Override Agreements, ask for none', 'The doors there still ask what they ask. An event that asks agreements takes no guests.', $words], false);
    }

    public function test_a_new_event_is_sent_with_its_times_read_where_the_organization_is_and_its_prices_in_minor_units(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $starts = self::at('+3 days');
        $ends = self::at('+3 days +2 hours');
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());

        $this->post('/admin/events', [
            'idempotencyKey' => self::KEY, 'title' => 'Safety evening', 'courseId' => 'none', 'description' => '', 'categoryIds' => [self::CATEGORY],
            'whoCanCome' => ['audience' => 'everyone'], 'private' => '0', 'note' => 'Bring shoes.', 'registration' => 'here', 'agreementsAsked' => '1',
            'pricingLevels' => [[self::ROW_ID => '', 'name' => '', 'memberPrice' => '20', 'nonmemberPrice' => '35.50', 'materialsFee' => '']], 'seats' => '6',
            'place' => ['type' => 'area', 'onlineLink' => 'https://x.example.org', 'words' => 'Not sent'],
            'startsAt' => self::typed($starts), 'endsAt' => self::typed($ends), 'areas' => [
                ['areaId' => self::AREA, 'startsAt' => self::typed($starts), 'endsAt' => self::typed(self::at('+3 days +1 hour'))],
                ['areaId' => 'AreaAreaAreaAreaArea02', 'startsAt' => '', 'endsAt' => ''],
                ['areaId' => '', 'startsAt' => '', 'endsAt' => ''],
            ],
        ])->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionMissing('admin.done');

        $call = $this->api->callsTo('POST', '/api/v1/events')[0];
        $this->assertSame(self::KEY, $call['headers']['Idempotency-Key']);
        $this->assertSame([
            'startsAt' => substr($starts, 0, 16).':00Z',
            'title' => 'Safety evening', 'categoryIds' => [self::CATEGORY], 'courseId' => null, 'private' => false, 'note' => 'Bring shoes.', 'registration' => 'here',
            'seats' => 6, 'pricingLevels' => [['memberPrice' => ['amount' => 2000, 'currency' => 'USD'], 'nonmemberPrice' => ['amount' => 3550, 'currency' => 'USD']]], 'agreementsAsked' => true, 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => []], 'place' => ['type' => 'area'],
            'endsAt' => substr($ends, 0, 16).':00Z', 'areas' => [
                ['areaId' => self::AREA, 'startsAt' => substr($starts, 0, 16).':00Z', 'endsAt' => substr(self::at('+3 days +1 hour'), 0, 16).':00Z'],
                ['areaId' => 'AreaAreaAreaAreaArea02'],
            ],
        ], $call['body']);
    }

    public function test_picking_a_course_fills_nothing_here_and_every_empty_field_is_sent_as_no_value(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());

        $this->post('/admin/events', [...self::startTyped(),
            'idempotencyKey' => self::KEY, 'title' => 'Typed with script off', 'courseId' => self::COURSE, 'description' => 'Not sent', 'categoryIds' => [self::CATEGORY],
            'whoCanCome' => ['audience' => 'members'], 'agreementsAsked' => '0',
            'pricingLevels' => [['memberPrice' => '', 'nonmemberPrice' => '', 'materialsFee' => '']], 'seats' => '', 'place' => ['type' => ''], 'endsAt' => '',
        ])->assertRedirect();

        $this->assertSame(['startsAt' => self::newStart(), 'courseId' => self::COURSE], $this->api->callsTo('POST', '/api/v1/events')[0]['body'], 'A class is sent none of its course\'s facts.');
    }

    public function test_a_general_event_started_from_another_sends_the_one_it_starts_from_and_no_course(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());

        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'title' => 'Open night', 'courseId' => 'none', 'fromEventId' => self::EVENT])->assertRedirect();

        $this->assertSame(['startsAt' => self::newStart(), 'title' => 'Open night', 'courseId' => null, 'fromEventId' => self::EVENT], $this->api->callsTo('POST', '/api/v1/events')[0]['body']);
    }

    public function test_no_price_is_sent_where_people_just_come_and_no_nonmembers_price_for_members(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());
        $prices = [['memberPrice' => '5', 'nonmemberPrice' => '10', 'materialsFee' => '2']];

        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'title' => 'Open night', 'registration' => 'none', 'pricingLevels' => $prices, 'seats' => '8'])->assertRedirect();
        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'title' => 'Members class', 'whoCanCome' => ['audience' => 'members'], 'registration' => 'here', 'pricingLevels' => $prices])->assertRedirect();

        $calls = $this->api->callsTo('POST', '/api/v1/events');
        $this->assertSame(['startsAt' => self::newStart(), 'title' => 'Open night', 'registration' => 'none'], $calls[0]['body']);
        $this->assertSame(['startsAt' => self::newStart(), 'title' => 'Members class', 'registration' => 'here', 'pricingLevels' => [['memberPrice' => ['amount' => 500, 'currency' => 'USD'], 'materialsFee' => ['amount' => 200, 'currency' => 'USD']]], 'whoCanCome' => ['audience' => 'members', 'ageLines' => []]], $calls[1]['body']);
    }

    public function test_a_new_event_with_no_start_is_refused_on_its_field_and_nothing_is_sent(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptChoices();

        $this->post('/admin/events', ['idempotencyKey' => self::KEY, 'title' => 'Open night', 'startsAt' => '', 'endsAt' => ''])
            ->assertRedirect('http://localhost/admin/events/new');
        $page = $this->get('/admin/events/new')->assertOk();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/events'));
        $page->assertSee('Give when it starts.');
        $this->assertMatchesRegularExpression('/is-invalid" id="event-startsAt"/', (string) $page->getContent());
    }

    public function test_a_time_the_clocks_skip_is_refused_on_its_field_and_nothing_is_sent(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptChoices();

        $this->post('/admin/events', ['idempotencyKey' => self::KEY, 'title' => 'Open night', 'startsAt' => self::skipped(), 'endsAt' => ''])
            ->assertRedirect('http://localhost/admin/events/new');
        $page = $this->get('/admin/events/new')->assertOk();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/events'));
        $page->assertSee('Give a time outside the hour the clocks skip.');
        $this->assertMatchesRegularExpression('/is-invalid" id="event-startsAt"/', (string) $page->getContent());
        $page->assertSee('value="'.self::skipped().'"', false)->assertSee('value="Open night"', false);
    }

    public function test_an_amount_that_is_not_one_is_refused_on_its_field(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptChoices();

        $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'title' => 'A class', 'registration' => 'here', 'pricingLevels' => [['memberPrice' => '20.555']], 'seats' => 'six'])
            ->assertRedirect('http://localhost/admin/events/new');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/events'));
        $this->assertSame(['pricingLevels.0.memberPrice' => 'Enter an amount, with at most 2 decimal places, or leave it empty.', 'seats' => 'Give a whole number, or leave it empty.'], session('admin.refusal')['fields']);
    }

    public function test_an_area_another_event_holds_is_drawn_on_the_form_in_the_servers_words_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptChoices();
        $words = 'Area one is held then by Open night, from 19:00 to 22:00.';
        $this->api->respond('POST', '/api/v1/events', 409, self::refused('areaClash', $words, ['startsAt' => $words]));

        $response = $this->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'title' => 'Safety class one', 'place' => ['type' => 'area'], 'areas' => [['areaId' => self::AREA]]]);

        $response->assertRedirect('http://localhost/admin/events/new');
        $page = $this->get('/admin/events/new')->assertOk();

        $page->assertSee($words)->assertSee('value="Safety class one"', false)->assertSee('name="place[type]" value="area" checked', false);
        $this->assertMatchesRegularExpression('/is-invalid" id="event-startsAt"/', (string) $page->getContent());
    }

    public function test_a_form_saved_in_the_modal_is_answered_as_the_script_reads_it(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());

        $this->withHeader(RespondToModal::HEADER, '1')->post('/admin/events', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'title' => 'Safety class one'])
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/events/'.self::EVENT);
    }

    public function test_a_classs_change_form_asks_only_what_is_its_own_and_draws_its_courses_facts_read_only(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $drawn = ['title' => 'Safety class one', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => self::COURSE,
            'private' => '0', 'registration' => 'here', 'agreementsAsked' => '1', 'note' => ''];
        $class = [...$drawn, 'type' => 'class', 'drawn' => $drawn, 'etag' => self::EVENT_TAG];

        $page = $this->get('/admin/events/'.self::EVENT);
        $this->patch('/admin/events/'.self::EVENT, $class)->assertSessionHas('admin.done', 'Nothing changed');
        $this->patch('/admin/events/'.self::EVENT, [...$class, 'title' => 'Typed anyway', 'whoCanCome' => ['audience' => 'members'], 'note' => 'Bring gloves.', 'seats' => '', 'pricingLevels' => [['memberPrice' => '0', 'nonmemberPrice' => '35.00', 'materialsFee' => '5']]])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'Event saved');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSee('name="private" value="0" checked', false);
        $page->assertSee('data-testid="classCourseFacts"', false)->assertSee('href="http://localhost/admin/courses/'.self::COURSE.'">Edit it on the course</a>', false);
        foreach (['name="title"', 'name="description"', 'name="categoryIds[]"', 'name="whoCanCome[audience]"', 'name="agreementsAsked"', 'name="pricingLevels[', 'name="seats"', 'name="drawn[pricingLevels]', 'name="drawn[seats]"'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, 'A class\'s form offers none of its course\'s facts: '.$absent);
        }
        $calls = $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT);
        $this->assertCount(1, $calls);
        $this->assertSame(['note' => 'Bring gloves.'], $calls[0]['body'], 'A class is sent none of its course\'s prices or seats, whatever the form held.');
    }

    public function test_a_general_events_change_form_draws_who_can_come_as_one_section_and_sends_it_only_where_changed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $general = self::managed([], ['type' => 'generalEvent', 'course' => null, 'title' => 'Open evening', 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'untilAge' => 18, 'line' => 'withGuardian'], ['fromAge' => 18, 'untilAge' => null, 'line' => 'alone']]]]);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $general);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $general);
        $drawn = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none',
            'private' => '0', 'registration' => 'here', 'seats' => '6', 'pricingLevels' => '', 'agreementsAsked' => '1', 'note' => ''];
        $group = ['audience' => 'everyone', 'ageLines' => [['fromAge' => '0', 'line' => 'withGuardian'], ['fromAge' => '18', 'line' => 'alone']]];
        $form = [...$drawn, 'categoryIds' => [self::CATEGORY], 'whoCanCome' => $group, 'whoCanComeDrawn' => 'everyone 0:withGuardian 18:alone', 'drawn' => $drawn, 'etag' => self::EVENT_TAG];

        $html = (string) $this->get('/admin/events/'.self::EVENT)->getContent();
        $this->patch('/admin/events/'.self::EVENT, $form)->assertSessionHas('admin.done', 'Nothing changed');
        $this->patch('/admin/events/'.self::EVENT, [...$form, 'whoCanCome' => [...$group, 'audience' => 'members']]);

        $this->assertMatchesRegularExpression('#data-testid="eventCategories".*<li class="mh-chosen__pill" data-mh-pill="'.self::CATEGORY.'" data-testid="pill">\s*<input type="hidden" name="categoryIds\[\]" value="'.self::CATEGORY.'"#s', $html, 'Its categories are a line of pills that sends them as the form always sent them.');
        $this->assertStringContainsString('name="whoCanCome[ageLines][0][line]" value="withGuardian" checked', $html);
        $this->assertStringContainsString('name="whoCanCome[audience]" value="everyone" checked', $html);
        $this->assertSame([['whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'line' => 'withGuardian'], ['fromAge' => 18, 'line' => 'alone']]]]], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'));
    }

    public function test_a_levels_switch_off_sends_its_number_and_on_sends_none_and_the_total_row_sends_the_events_seats(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->fallback('POST', '/api/v1/events', 201, self::managed());
        $new = (string) $this->get('/admin/events/new')->getContent();
        $typed = ['idempotencyKey' => self::KEY, 'title' => 'Open evening', 'courseId' => 'none', 'registration' => 'here', 'seats' => '6'];
        $row = static fn (string $name, string $price, string $noLimit): array => [self::ROW_ID => '', 'name' => $name, 'memberPrice' => $price, 'noLimit' => $noLimit, 'limit' => '4'];

        foreach ([['1', '0', '1'], ['0', '1', '1'], ['1', '1', '1']] as [$total, $regular, $vip]) {
            $this->post('/admin/events', [...self::startTyped(), ...$typed, 'seatsNoLimit' => $total, 'pricingLevels' => [$row('Regular', '20', $regular), $row('VIP', '40', $vip)]])->assertRedirect();
        }

        $this->assertStringNotContainsString('name="seatLimit"', $new, 'No select of how seats are limited.');
        $this->assertMatchesRegularExpression('#<tr data-mh-seats-total data-testid="totalSeats"\s+hidden\s*>#', $new, 'A new event has no level yet, so no total row is shown.');
        $sent = array_map(static fn (array $call): array => array_intersect_key(is_array($call['body']) ? $call['body'] : [], ['seats' => true, 'pricingLevels' => true]), $this->api->callsTo('POST', '/api/v1/events'));
        $this->assertSame([
            ['pricingLevels' => [['name' => 'Regular', 'limit' => 4, 'memberPrice' => ['amount' => 2000, 'currency' => 'USD']], ['name' => 'VIP', 'memberPrice' => ['amount' => 4000, 'currency' => 'USD']]]],
            ['seats' => 6, 'pricingLevels' => [['name' => 'Regular', 'memberPrice' => ['amount' => 2000, 'currency' => 'USD']], ['name' => 'VIP', 'memberPrice' => ['amount' => 4000, 'currency' => 'USD']]]],
            ['pricingLevels' => [['name' => 'Regular', 'memberPrice' => ['amount' => 2000, 'currency' => 'USD']], ['name' => 'VIP', 'memberPrice' => ['amount' => 4000, 'currency' => 'USD']]]],
        ], $sent, 'A level\'s switch off sends its number and on sends none; the total\'s switch off sends the event\'s seats, on sends none.');
    }

    public function test_the_change_form_asks_the_guests_each_person_may_bring_and_sends_them_only_where_changed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $general = self::managed([], ['type' => 'generalEvent', 'course' => null, 'title' => 'Open evening', 'guestLimit' => 2]);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $general);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $general);
        $drawn = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none',
            'private' => '0', 'registration' => 'here', 'seats' => '6', 'guestLimit' => '2', 'pricingLevels' => '', 'agreementsAsked' => '1', 'note' => ''];
        $form = [...$drawn, 'categoryIds' => [self::CATEGORY], 'drawn' => $drawn, 'etag' => self::EVENT_TAG];

        $html = (string) $this->get('/admin/events/'.self::EVENT)->getContent();
        $this->patch('/admin/events/'.self::EVENT, $form)->assertSessionHas('admin.done', 'Nothing changed');
        $this->patch('/admin/events/'.self::EVENT, [...$form, 'guestLimit' => '4']);

        $this->assertStringContainsString('Guests each person may bring', $html);
        $this->assertMatchesRegularExpression('#name="guestLimit"[^>]*value="2"|value="2"[^>]*name="guestLimit"#', $html);
        $this->assertSame([['guestLimit' => 4]], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'));
    }

    public function test_the_change_form_draws_the_events_terms_as_one_table_and_sends_those_changed_in_whole_hours_an_emptied_one_as_null_and_the_refund_tick_the_other_way_round(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $general = self::managed([], ['type' => 'generalEvent', 'course' => null, 'title' => 'Open evening', 'registrationClosesHoursBefore' => 0, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100]);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $general);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $general);
        $drawn = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none',
            'private' => '0', 'registration' => 'here', 'seats' => '6', 'pricingLevels' => '', 'agreementsAsked' => '1', 'note' => '',
            'registrationClosesHoursBefore' => '0', 'cancelHoursBefore' => '24', 'cancellationFeePercent' => '100', 'pricingLevelChangeHoursBefore' => '', 'keepsMaterialsFee' => '0'];
        $form = [...$drawn, 'categoryIds' => [self::CATEGORY], 'drawn' => $drawn, 'etag' => self::EVENT_TAG,
            'registrationClosesHoursBefore' => ['amount' => '2', 'unit' => 'days'], 'cancelHoursBefore' => ['amount' => '1', 'unit' => 'days'], 'cancellationFeePercent' => '',
            'pricingLevelChangeHoursBefore' => ['amount' => '3', 'unit' => 'days'], 'keepsMaterialsFee' => '1'];

        $html = (string) $this->get('/admin/events/'.self::EVENT)->getContent();
        $this->patch('/admin/events/'.self::EVENT, $form);
        $keptBefore = ['pricingLevelChangeHoursBefore' => '72', 'keepsMaterialsFee' => '1'];
        $this->patch('/admin/events/'.self::EVENT, [...$drawn, ...$keptBefore, 'categoryIds' => [self::CATEGORY], 'drawn' => [...$drawn, ...$keptBefore], 'etag' => self::EVENT_TAG,
            'pricingLevelChangeHoursBefore' => ['amount' => '3', 'unit' => 'days'], 'keepsMaterialsFee' => '0']);

        $this->assertMatchesRegularExpression('#name="cancelHoursBefore\[amount\]"\s+value="1"#', $html);
        $this->assertStringContainsString('name="drawn[registrationClosesHoursBefore]" value="0"', $html);
        $this->assertMatchesRegularExpression('#Before the event starts.*Registration closes.*Switch pricing level.*Cancel for a full refund.*Refund materials fee.*Cancellation fee after deadline#s', $html);
        $this->assertMatchesRegularExpression('#name="keepsMaterialsFee" value="0" checked#', $html, 'An event that refunds the fee draws the tick ticked.');
        $body = array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body')[0] ?? [];
        $this->assertIsArray($body);
        ksort($body);
        $this->assertSame(['cancellationFeePercent' => null, 'keepsMaterialsFee' => true, 'pricingLevelChangeHoursBefore' => 72, 'registrationClosesHoursBefore' => 48], $body,
            'Each row typed otherwise is sent in whole hours, the change of option among them, and the tick unticked keeps the fee.');
        $this->assertSame(['keepsMaterialsFee' => false], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body')[1] ?? null, 'Ticked, the fee is refunded.');
    }

    public function test_when_a_seat_frees_follows_the_organizations_way_behind_its_switch_and_is_sent_only_as_the_switch_says(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/events', 201, self::managed());
        $own = self::managed(['waitlistModeOwn' => true], ['type' => 'generalEvent', 'course' => null, 'title' => 'Open evening', 'waitlistMode' => 'inTurn']);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $own);
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, $own);
        $created = ['idempotencyKey' => self::KEY, 'title' => 'Open evening', 'courseId' => 'none', 'categoryIds' => [self::CATEGORY], 'whoCanCome' => ['audience' => 'everyone'],
            'private' => '0', 'registration' => 'here', 'agreementsAsked' => '1', 'place' => ['type' => ''], 'startsAt' => self::typed(self::at('+3 days')), 'endsAt' => ''];
        $drawn = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none',
            'private' => '0', 'registration' => 'here', 'seats' => '6', 'guestLimit' => '0', 'waitlistMode' => 'inTurn', 'waitlistFollowsOrganizationSettings' => '0', 'pricingLevels' => '', 'agreementsAsked' => '1', 'note' => ''];

        $new = (string) $this->get('/admin/events/new')->getContent();
        $ownPage = (string) $this->get('/admin/events/'.self::EVENT)->getContent();
        $this->post('/admin/events', [...$created, 'waitlistFollowsOrganizationSettings' => '1']);
        $this->post('/admin/events', [...$created, 'waitlistFollowsOrganizationSettings' => '0', 'waitlistMode' => 'everyone']);
        $this->patch('/admin/events/'.self::EVENT, ['etag' => self::EVENT_TAG, ...$drawn, 'categoryIds' => [self::CATEGORY], 'waitlistFollowsOrganizationSettings' => '1', 'drawn' => $drawn]);

        $this->assertMatchesRegularExpression('#name="waitlistFollowsOrganizationSettings"[^>]*checked#', $new, 'A new event follows the organization\'s way.');
        $this->assertStringContainsString('data-mh-enabled-when="waitlistFollowsOrganizationSettings:" disabled', $new, 'While it follows, the choices are disabled.');
        $this->assertStringContainsString('name="waitlistMode" value="everyone" checked', $new, 'They show the organization\'s way.');
        $this->assertStringContainsString('Set on the Event settings page; switch it off to set this event\'s own. Guests are always this event\'s own.', $new);
        $this->assertDoesNotMatchRegularExpression('#name="waitlistFollowsOrganizationSettings"[^>]*checked#', $ownPage, 'An event that states its own way is drawn off the switch.');
        $this->assertStringContainsString('name="waitlistMode" value="inTurn" checked', $ownPage);
        $this->assertStringNotContainsString('data-mh-enabled-when="waitlistFollowsOrganizationSettings:" disabled', $ownPage);
        $this->assertSame([false, 'everyone'], array_map(static fn (array $call): string|false => is_array($call['body']) && array_key_exists('waitlistMode', $call['body']) ? $call['body']['waitlistMode'] : false, $this->api->callsTo('POST', '/api/v1/events')), 'Following, a new event sends none; off, its choice.');
        $this->assertSame([['waitlistMode' => null]], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'), 'Switched on where it stated its own, it is sent as following.');
    }

    public function test_a_published_event_is_not_offered_private_keeps_its_course_and_a_refusal_comes_back_to_the_form(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]));
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 422, self::refused('privateNotPublished', 'A published event is never made private.', ['private' => 'Cancel it instead.']));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $response = $this->patch('/admin/events/'.self::EVENT, ['etag' => self::EVENT_TAG, 'private' => '1', 'registration' => 'here', 'type' => 'class', 'drawn' => ['private' => '0']]);

        $page->assertDontSee('name="private"', false)->assertSee('data-testid="courseFixed"', false)->assertDontSee('name="courseId"', false);
        $this->assertBackWithRefusal($response, 'http://localhost/admin/events/'.self::EVENT, 'A published event is never made private.');
    }

    public function test_publishing_an_event_that_lacks_something_draws_what_it_lacks_on_its_page(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->respond('POST', '/api/v1/events/'.self::EVENT.'/publish', 422, self::refused('eventIncomplete', 'This event lacks what publishing it needs.', [
            'place' => 'It needs a location.', 'pricingLevels.0.nonmemberPrice' => 'It is for everyone and people register here, so it needs a nonmember\'s price, zero where it is free.',
        ]));

        $this->post('/admin/events/'.self::EVENT.'/publication', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY])->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $this->assertSame(self::KEY, $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/publish')[0]['headers']['Idempotency-Key']);
        $page->assertSee('data-testid="publishRefused"', false)->assertSee('This event lacks what publishing it needs.')->assertSee('It needs a location.');
        $page->assertSee('so it needs a nonmember&#039;s price', false);
    }

    public function test_publishing_goes_back_to_the_event_and_says_it_is_on_the_calendar(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('POST', '/api/v1/events/'.self::EVENT.'/publish', 200, self::managed(['state' => 'published']));

        $this->post('/admin/events/'.self::EVENT.'/publication', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'Event published');
    }

    public function test_canceling_sends_its_reason_and_a_refusal_opens_the_box_again_with_it(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->respond('POST', '/api/v1/events/'.self::EVENT.'/cancel', 200, self::managed(['state' => 'canceled'], ['cancellation' => ['canceledAt' => self::at('now'), 'reason' => 'The instructor is ill.']]));
        $this->api->respond('POST', '/api/v1/events/'.self::EVENT.'/cancel', 409, self::refused('eventEnded', 'This event is over, so it is not canceled.'));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $this->post('/admin/events/'.self::EVENT.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'reason' => 'The instructor is ill.'])->assertSessionMissing('admin.done');
        $this->post('/admin/events/'.self::EVENT.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'reason' => 'Again.'])->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $this->assertSame(['reason' => 'The instructor is ill.'], $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/cancel')[0]['body']);
        $page->assertSee('This event is over, so it is not canceled.')->assertSee('id="cancelEvent" data-mh-confirm-action  data-testid="cancelBox"   open', false);
    }
}
