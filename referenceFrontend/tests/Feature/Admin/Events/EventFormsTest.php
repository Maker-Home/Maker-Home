<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\AnswerModal;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The forms that make an event, change its facts, give it its times and place, publish it, cancel it and
 * repeat it (docs/design.md W-39, W-54, EVT-8, EVT-15): what each draws, what it sends the API, what it
 * leaves for the server to fill, and how a refusal comes back in the server's words on the form.
 */
final class EventFormsTest extends EventsScreenTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    public function test_new_event_is_a_form_page_that_opens_in_a_modal_with_the_choices_the_api_gives(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->api->answer('GET', '/api/v1/eventAreas', 200, A::list([self::area(self::AREA, 'Area one'), self::area('AreaAreaAreaAreaArea02', 'Wood shop')]));
        $this->scriptChoices();

        $page = $this->get('/admin/events/new');

        self::assertAdminPage($page);
        $page->assertSee('data-mh-modal-body', false)->assertSee('data-testid="eventForm"', false)->assertSee('Create the event');
        $page->assertSeeInOrder(['>Area one</option>', '>Wood shop</option>'], false)->assertSee('Sample category')->assertSee('A class of Sample course')->assertSee('None: a general event');
        $page->assertSee('name="whoCanCome[audience]" value="everyone" checked', false)->assertSee('name="registration" value="here" checked', false);
        $page->assertSee('<legend class="form-label">Registration</legend>', false)->assertSeeInOrder(['Required: people register here', 'Not needed: just show up', 'It is free.', 'On another site: sign-up is elsewhere', 'Say where in the event&#039;s text.'], false);
        $page->assertDontSee('How a person comes')->assertDontSee('Registers here')->assertDontSee('Just comes')->assertDontSee('Signs up elsewhere');
        $page->assertSee('name="waiverAsked" value="1" checked', false)->assertSee('name="place[type]" value="" checked', false)->assertSee('name="private" value="0" checked', false);
        $page->assertSee('data-mh-shown-when="registration:here"', false)->assertSee('<legend class="form-label">Who can attend</legend>', false)->assertSee('name="note"', false);
        $page->assertSee('value="none" selected', false)->assertDontSee('name="audience"', false);
        $page->assertSee('<script src="/assets/formFits.js?v=', false);
        $page->assertDontSee('name="instructor', false)->assertDontSee('refund');
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', (string) $page->getContent());
    }

    public function test_a_list_to_choose_from_that_the_api_refuses_is_offered_empty_beside_its_refusal(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->api->answer('GET', '/api/v1/eventAreas', 403, A::refusal('permissionMissing', 'You may not see the areas.', [], 'events.event.manage'));
        $this->scriptChoices();

        $page = $this->get('/admin/events/new')->assertOk();

        $page->assertSee('You may not see the areas.')->assertDontSee('>Area one</option>', false)->assertSee('Sample category');
    }

    public function test_both_forms_that_place_an_event_ask_the_events_list_of_areas_and_never_the_areas_list(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published']));

        $this->get('/admin/events/new')->assertOk()->assertSee('>Area one</option>', false);
        $this->get('/admin/events/'.self::EVENT.'/meetings')->assertOk()->assertSee('>Area one</option>', false);

        $this->assertSame([['limit' => '200'], ['limit' => '200']], array_map(static fn (array $call): array => $call['query'], $this->api->callsTo('GET', '/api/v1/eventAreas')));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/areas'));
    }

    public function test_book_an_area_is_the_same_form_with_private_and_an_area_chosen(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->scriptChoices();

        $page = $this->get('/admin/events/new?hold=1')->assertOk();

        $page->assertSee('Book the area')->assertSee('only admins see it');
        $page->assertSee('name="private" value="1" checked', false)->assertSee('name="registration" value="none" checked', false);
        $page->assertSee('name="place[type]" value="area" checked', false)->assertSee('name="hold" value="1"', false);
    }

    public function test_start_from_this_one_names_the_event_and_chooses_nothing_so_the_server_fills_it(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $page = $this->get('/admin/events/new?from='.self::EVENT)->assertOk();

        $page->assertSee('Starting from Safety class one')->assertSee('name="fromEventId" value="'.self::EVENT.'"', false);
        $page->assertSee('As in the event it starts from');
        $page->assertSee('data-testid="classCourseFacts"', false)->assertSee('name="type" value="class"', false)->assertDontSee('name="title"', false);
        $page->assertDontSee('value="here" checked', false)->assertDontSee('value="here" checked', false)->assertDontSee('name="waiverAsked" value="1" checked', false);
    }

    public function test_a_new_event_is_sent_with_its_times_read_where_the_organization_is_and_its_prices_in_minor_units(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $starts = self::at('+3 days');
        $ends = self::at('+3 days +2 hours');
        $this->api->answer('POST', '/api/v1/events', 201, self::managed());

        $this->post('/admin/events', [
            'idempotencyKey' => self::KEY, 'title' => 'Safety evening', 'courseId' => 'none', 'description' => '', 'categoryIds' => [self::CATEGORY],
            'whoCanCome' => ['audience' => 'everyone'], 'private' => '0', 'note' => 'Bring shoes.', 'registration' => 'here', 'waiverAsked' => '1',
            'prices' => ['member' => '20', 'nonmember' => '35.50', 'materialsFee' => ''], 'seats' => '6',
            'place' => ['type' => 'area', 'areaId' => self::AREA, 'onlineLink' => 'https://x.example.org', 'words' => 'Not sent'],
            'meetings' => [['startsAt' => self::typed($starts), 'endsAt' => self::typed($ends)]],
        ])->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'The event was created.');

        $call = $this->api->callsTo('POST', '/api/v1/events')[0];
        $this->assertSame(self::KEY, $call['headers']['Idempotency-Key']);
        $this->assertSame([
            'title' => 'Safety evening', 'categoryIds' => [self::CATEGORY], 'courseId' => null, 'private' => false, 'note' => 'Bring shoes.', 'registration' => 'here',
            'seats' => 6, 'prices' => ['member' => ['amount' => 2000, 'currency' => 'USD'], 'nonmember' => ['amount' => 3550, 'currency' => 'USD']],
            'waiverAsked' => true, 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => []], 'place' => ['type' => 'area', 'areaId' => self::AREA],
            'meetings' => [['startsAt' => substr($starts, 0, 16).':00Z', 'endsAt' => substr($ends, 0, 16).':00Z']],
        ], $call['body']);
    }

    public function test_picking_a_course_fills_nothing_here_and_every_empty_field_is_sent_as_no_value(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->api->answer('POST', '/api/v1/events', 201, self::managed());

        $this->post('/admin/events', [
            'idempotencyKey' => self::KEY, 'title' => 'Typed with script off', 'courseId' => self::COURSE, 'description' => 'Not sent', 'categoryIds' => [self::CATEGORY],
            'whoCanCome' => ['audience' => 'members'], 'waiverAsked' => '0',
            'prices' => ['member' => '', 'nonmember' => '', 'materialsFee' => ''], 'seats' => '', 'place' => ['type' => ''],
            'meetings' => [['startsAt' => '', 'endsAt' => '']],
        ])->assertRedirect();

        $this->assertSame(['courseId' => self::COURSE], $this->api->callsTo('POST', '/api/v1/events')[0]['body'], 'A class is sent none of its course\'s facts.');
    }

    public function test_a_general_event_started_from_another_sends_the_one_it_starts_from_and_no_course(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->api->answer('POST', '/api/v1/events', 201, self::managed());

        $this->post('/admin/events', ['idempotencyKey' => self::KEY, 'title' => 'Open night', 'courseId' => 'none', 'fromEventId' => self::EVENT])->assertRedirect();

        $this->assertSame(['title' => 'Open night', 'courseId' => null, 'fromEventId' => self::EVENT], $this->api->callsTo('POST', '/api/v1/events')[0]['body']);
    }

    public function test_no_price_is_sent_where_people_just_come_and_no_nonmembers_price_for_members(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->api->answer('POST', '/api/v1/events', 201, self::managed());
        $prices = ['member' => '5', 'nonmember' => '10', 'materialsFee' => '2'];

        $this->post('/admin/events', ['idempotencyKey' => self::KEY, 'title' => 'Open night', 'registration' => 'none', 'prices' => $prices, 'seats' => '8'])->assertRedirect();
        $this->post('/admin/events', ['idempotencyKey' => self::KEY, 'title' => 'Members class', 'whoCanCome' => ['audience' => 'members'], 'registration' => 'here', 'prices' => $prices])->assertRedirect();
        $this->post('/admin/events', ['idempotencyKey' => self::KEY, 'title' => 'A fair', 'registration' => 'elsewhere', 'prices' => $prices, 'place' => ['type' => 'elsewhere', 'words' => 'The fair grounds']])->assertRedirect();

        $calls = $this->api->callsTo('POST', '/api/v1/events');
        $this->assertSame(['title' => 'Open night', 'registration' => 'none'], $calls[0]['body']);
        $this->assertSame(['title' => 'Members class', 'registration' => 'here', 'prices' => ['member' => ['amount' => 500, 'currency' => 'USD'], 'materialsFee' => ['amount' => 200, 'currency' => 'USD']], 'whoCanCome' => ['audience' => 'members', 'ageLines' => []]], $calls[1]['body']);
        $this->assertSame(['title' => 'A fair', 'registration' => 'elsewhere', 'place' => ['type' => 'elsewhere', 'words' => 'The fair grounds']], $calls[2]['body']);
    }

    public function test_a_time_the_clocks_skip_is_refused_on_its_field_and_nothing_is_sent(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->scriptChoices();

        $this->post('/admin/events', ['idempotencyKey' => self::KEY, 'title' => 'Open night', 'meetings' => [['startsAt' => self::skipped(), 'endsAt' => '']]])
            ->assertRedirect('http://localhost/admin/events/new');
        $page = $this->get('/admin/events/new')->assertOk();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/events'));
        $page->assertSee('Give a time outside the hour the clocks skip.');
        $this->assertMatchesRegularExpression('/is-invalid" id="event-meetings-0-startsAt"/', (string) $page->getContent());
        $page->assertSee('value="'.self::skipped().'"', false)->assertSee('value="Open night"', false);
    }

    public function test_an_amount_that_is_not_one_is_refused_on_its_field(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->scriptChoices();

        $this->post('/admin/events', ['idempotencyKey' => self::KEY, 'title' => 'A class', 'registration' => 'here', 'prices' => ['member' => '20.555'], 'seats' => 'six'])
            ->assertRedirect('http://localhost/admin/events/new');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/events'));
        $this->assertSame(['prices.member' => 'Give an amount with at most 2 decimal places, or leave it empty.', 'seats' => 'Give a whole number, or leave it empty.'], session('admin.refusal')['fields']);
    }

    public function test_an_area_another_event_holds_is_drawn_on_the_form_in_the_servers_words_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->scriptChoices();
        $words = 'Area one is held then by Open night, from 19:00 to 22:00.';
        $this->api->answer('POST', '/api/v1/events', 409, self::refused('areaClash', $words, ['meetings.0.startsAt' => $words]));

        $response = $this->post('/admin/events', ['idempotencyKey' => self::KEY, 'title' => 'Safety class one', 'place' => ['type' => 'area', 'areaId' => self::AREA], 'meetings' => [['startsAt' => self::typed(self::at('+3 days'))]]]);

        $response->assertRedirect('http://localhost/admin/events/new');
        $page = $this->get('/admin/events/new')->assertOk();

        $page->assertSee($words)->assertSee('value="Safety class one"', false)->assertSee('name="place[type]" value="area" checked', false);
        $this->assertMatchesRegularExpression('/is-invalid" id="event-meetings-0-startsAt"/', (string) $page->getContent());
    }

    public function test_a_form_saved_in_the_modal_is_answered_as_the_script_reads_it(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->api->answer('POST', '/api/v1/events', 201, self::managed());

        $this->withHeader(AnswerModal::HEADER, '1')->post('/admin/events', ['idempotencyKey' => self::KEY, 'title' => 'Safety class one'])
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/events/'.self::EVENT);
    }

    public function test_a_classs_change_form_asks_only_what_is_its_own_and_draws_its_courses_facts_read_only(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $drawn = ['title' => 'Safety class one', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => self::COURSE,
            'private' => '0', 'registration' => 'here', 'waiverAsked' => '1', 'note' => ''];
        $class = [...$drawn, 'type' => 'class', 'drawn' => $drawn, 'etag' => self::EVENT_TAG];

        $page = $this->get('/admin/events/'.self::EVENT.'/edit');
        $this->patch('/admin/events/'.self::EVENT, $class)->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->patch('/admin/events/'.self::EVENT, [...$class, 'title' => 'Typed anyway', 'whoCanCome' => ['audience' => 'members'], 'note' => 'Bring gloves.', 'seats' => '', 'prices' => ['member' => '0', 'nonmember' => '35.00', 'materialsFee' => '5']])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'The event was changed.');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSee('name="private" value="0" checked', false);
        $page->assertSee('data-testid="classCourseFacts"', false)->assertSee('href="http://localhost/admin/courses/'.self::COURSE.'">Edit it on the course</a>', false);
        foreach (['name="title"', 'name="description"', 'name="categoryIds[]"', 'name="whoCanCome[audience]"', 'name="waiverAsked"', 'name="prices[', 'name="seats"', 'name="drawn[prices]', 'name="drawn[seats]"'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, 'A class\'s form offers none of its course\'s facts: '.$absent);
        }
        $calls = $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT);
        $this->assertCount(1, $calls);
        $this->assertSame(['note' => 'Bring gloves.'], $calls[0]['body'], 'A class is sent none of its course\'s prices or seats, whatever the form held.');
    }

    public function test_a_general_events_change_form_draws_who_can_come_as_one_section_and_sends_it_only_where_changed(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $general = self::managed([], ['type' => 'generalEvent', 'course' => null, 'title' => 'Open evening', 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'untilAge' => 18, 'line' => 'withGuardian'], ['fromAge' => 18, 'untilAge' => null, 'line' => 'alone']]]]);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, $general);
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $general);
        $drawn = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none',
            'private' => '0', 'registration' => 'here', 'seats' => '6', 'prices' => ['member' => '20.00', 'nonmember' => '35.00', 'materialsFee' => ''], 'waiverAsked' => '1', 'note' => ''];
        $group = ['audience' => 'everyone', 'ageLines' => [['fromAge' => '0', 'line' => 'withGuardian'], ['fromAge' => '18', 'line' => 'alone']]];
        $form = [...$drawn, 'categoryIds' => [self::CATEGORY], 'whoCanCome' => $group, 'whoCanComeDrawn' => 'everyone 0:withGuardian 18:alone', 'drawn' => $drawn, 'etag' => self::EVENT_TAG];

        $html = (string) $this->get('/admin/events/'.self::EVENT.'/edit')->getContent();
        $this->patch('/admin/events/'.self::EVENT, $form)->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->patch('/admin/events/'.self::EVENT, [...$form, 'whoCanCome' => [...$group, 'audience' => 'members']]);

        $this->assertStringContainsString('name="whoCanCome[ageLines][0][line]" value="withGuardian" checked', $html);
        $this->assertStringContainsString('name="whoCanCome[audience]" value="everyone" checked', $html);
        $this->assertSame([['whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'line' => 'withGuardian'], ['fromAge' => 18, 'line' => 'alone']]]]], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'));
    }

    public function test_the_change_form_asks_the_guests_each_person_may_bring_and_sends_them_only_where_changed(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $general = self::managed([], ['type' => 'generalEvent', 'course' => null, 'title' => 'Open evening', 'guestLimit' => 2]);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, $general);
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $general);
        $drawn = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none',
            'private' => '0', 'registration' => 'here', 'seats' => '6', 'guestLimit' => '2', 'prices' => ['member' => '20.00', 'nonmember' => '35.00', 'materialsFee' => ''], 'waiverAsked' => '1', 'note' => ''];
        $form = [...$drawn, 'categoryIds' => [self::CATEGORY], 'drawn' => $drawn, 'etag' => self::EVENT_TAG];

        $html = (string) $this->get('/admin/events/'.self::EVENT.'/edit')->getContent();
        $this->patch('/admin/events/'.self::EVENT, $form)->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->patch('/admin/events/'.self::EVENT, [...$form, 'guestLimit' => '4']);

        $this->assertStringContainsString('Guests each person may bring', $html);
        $this->assertMatchesRegularExpression('#name="guestLimit"[^>]*value="2"|value="2"[^>]*name="guestLimit"#', $html);
        $this->assertSame([['guestLimit' => 4]], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'));
    }

    public function test_when_a_seat_frees_is_offered_with_the_organizations_default_chosen_sent_only_where_changed_and_said_on_the_page(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->answer('POST', '/api/v1/events', 201, self::managed());
        $general = self::managed([], ['type' => 'generalEvent', 'course' => null, 'title' => 'Open evening', 'waitlistMode' => 'inTurn']);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, $general);
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $general);
        $created = ['idempotencyKey' => self::KEY, 'title' => 'Open evening', 'courseId' => 'none', 'categoryIds' => [self::CATEGORY], 'whoCanCome' => ['audience' => 'everyone'],
            'private' => '0', 'registration' => 'here', 'waiverAsked' => '1', 'place' => ['type' => ''], 'meetings' => [['startsAt' => self::typed(self::at('+3 days')), 'endsAt' => '']]];
        $drawn = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => 'none',
            'private' => '0', 'registration' => 'here', 'seats' => '6', 'guestLimit' => '0', 'waitlistMode' => 'inTurn', 'prices' => ['member' => '20.00', 'nonmember' => '35.00', 'materialsFee' => ''], 'waiverAsked' => '1', 'note' => ''];

        $new = (string) $this->get('/admin/events/new')->getContent();
        $this->post('/admin/events', [...$created, 'waitlistMode' => 'everyone', 'drawn' => ['waitlistMode' => 'everyone']]);
        $this->post('/admin/events', [...$created, 'waitlistMode' => 'inTurn', 'drawn' => ['waitlistMode' => 'everyone']]);
        $this->patch('/admin/events/'.self::EVENT, ['etag' => self::EVENT_TAG, ...$drawn, 'categoryIds' => [self::CATEGORY], 'waitlistMode' => 'everyone', 'drawn' => $drawn]);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $this->assertStringContainsString('When a seat frees', $new);
        $this->assertStringContainsString('name="waitlistMode" value="everyone" checked', $new);
        $this->assertStringContainsString('Message everyone on the waiting list', $new);
        $this->assertStringContainsString('Offer it to the next in line', $new);
        $this->assertSame([false, 'inTurn'], array_map(static fn (array $call): string|false => $call['body']['waitlistMode'] ?? false, $this->api->callsTo('POST', '/api/v1/events')), 'The default is sent only where another way is chosen.');
        $this->assertSame([['waitlistMode' => 'everyone']], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'));
        $page->assertSeeInOrder(['When a seat frees', 'data-testid="waitlistMode"', 'Offer it to the next in line'], false);
    }

    public function test_a_published_event_is_not_offered_private_keeps_its_course_and_a_refusal_comes_back_to_the_form(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]));
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 422, self::refused('privateNotPublished', 'A published event is never made private.', ['private' => 'Cancel it instead.']));

        $page = $this->get('/admin/events/'.self::EVENT.'/edit')->assertOk();
        $response = $this->patch('/admin/events/'.self::EVENT, ['etag' => self::EVENT_TAG, 'private' => '1', 'registration' => 'here', 'type' => 'class', 'drawn' => ['private' => '0']]);

        $page->assertDontSee('name="private"', false)->assertSee('data-testid="courseFixed"', false)->assertDontSee('name="courseId"', false);
        $this->assertBackWithRefusal($response, 'http://localhost/admin/events/'.self::EVENT.'/edit', 'A published event is never made private.');
    }

    public function test_the_times_form_draws_each_meeting_where_the_organization_is_and_moves_it_keeping_its_row(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $event = self::managed(['state' => 'published']);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 200, $event);
        $meeting = $event['meetings'][0];
        $later = self::at('+4 days');

        $page = $this->get('/admin/events/'.self::EVENT.'/meetings');
        $this->put('/admin/events/'.self::EVENT.'/meetings', [
            'etag' => self::EVENT_TAG,
            'meetings' => [
                ['id' => self::MEETING, 'etag' => '"r7ee2fc2fade40c86bab3042cbed2b4f2"', 'startsAt' => self::typed($meeting['startsAt']), 'endsAt' => self::typed($meeting['endsAt']), 'shownStartsAt' => $meeting['startsAt'], 'shownEndsAt' => $meeting['endsAt']],
                ['id' => 'OtherMeetingOtherMeet01', 'etag' => '"r6d06ac51e888c28856ab54d9d634c1e3"', 'startsAt' => self::typed($later), 'endsAt' => '', 'remove' => '1'],
                ['startsAt' => self::typed($later), 'endsAt' => ''],
                ['startsAt' => '', 'endsAt' => ''],
            ],
            'place' => ['type' => 'online', 'areaId' => self::AREA, 'onlineLink' => 'https://meet.example.org/class'],
            'reason' => 'The room was needed.',
        ])->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'The times and the location were saved.');

        self::assertAdminPage($page);
        $page->assertSee('Move the event')->assertSee('Move it')->assertSee('>Reason</label>', false);
        $page->assertSee('name="meetings[0][startsAt]" value="'.self::typed($meeting['startsAt']).'"', false)->assertSee('name="meetings[0][id]" value="'.self::MEETING.'"', false);
        $page->assertSee('name="meetings[3][startsAt]" value=""', false)->assertDontSee('name="meetings[4][startsAt]"', false);
        $this->assertSame([
            'meetings' => [
                ['startsAt' => $meeting['startsAt'], 'endsAt' => $meeting['endsAt'], 'id' => self::MEETING],
                ['startsAt' => substr($later, 0, 16).':00Z'],
            ],
            'place' => ['type' => 'online', 'onlineLink' => 'https://meet.example.org/class'],
            'reason' => 'The room was needed.',
        ], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings')[0]['body']);
    }

    public function test_the_times_form_of_a_draft_asks_no_reason_and_a_clash_is_drawn_in_the_servers_words(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $words = 'Area one is held then by Open night, from 19:00 to 22:00.';
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 409, self::refused('areaClash', $words, ['meetings.0.startsAt' => $words]));

        $page = $this->get('/admin/events/'.self::EVENT.'/meetings')->assertOk();
        $response = $this->put('/admin/events/'.self::EVENT.'/meetings', ['etag' => self::EVENT_TAG, 'meetings' => [['startsAt' => self::typed(self::at('+5 days'))]], 'place' => ['type' => 'area', 'areaId' => self::AREA]]);

        $page->assertSee('Times and location')->assertDontSee('>Reason</label>', false);
        $response->assertRedirect('http://localhost/admin/events/'.self::EVENT.'/meetings');
        $this->get('/admin/events/'.self::EVENT.'/meetings')->assertSee('data-testid="doubleBooking"', false)->assertSee($words);
    }

    public function test_the_times_form_refuses_a_skipped_time_and_a_place_not_chosen_before_sending(): void
    {
        $this->holding(PermissionKey::EventsEventManage);

        $this->put('/admin/events/'.self::EVENT.'/meetings', ['etag' => self::EVENT_TAG, 'meetings' => [['startsAt' => self::skipped()]]])->assertRedirect('http://localhost/admin/events/'.self::EVENT.'/meetings');

        $this->assertSame(['meetings.0.startsAt' => 'Give a time outside the hour the clocks skip.', 'place.type' => 'Choose where it is.'], session('admin.refusal')['fields']);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings'));
    }

    public function test_publishing_an_event_that_lacks_something_draws_what_it_lacks_on_its_page(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/publication', 422, self::refused('eventIncomplete', 'This event lacks what publishing it needs.', [
            'meetings' => 'It needs a meeting.', 'prices.nonmember' => 'It is for everyone and people register here, so it needs a nonmember\'s price, zero where it is free.',
        ]));

        $this->post('/admin/events/'.self::EVENT.'/publication', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY])->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $this->assertSame(self::KEY, $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/publication')[0]['headers']['Idempotency-Key']);
        $page->assertSee('data-testid="publishRefused"', false)->assertSee('This event lacks what publishing it needs.')->assertSee('It needs a meeting.');
        $page->assertSee('so it needs a nonmember&#039;s price', false);
    }

    public function test_publishing_goes_back_to_the_event_and_says_it_is_on_the_calendar(): void
    {
        $this->holding(PermissionKey::EventsEventManage);
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/publication', 200, self::managed(['state' => 'published']));

        $this->post('/admin/events/'.self::EVENT.'/publication', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', 'The event was published. It is on the calendar now.');
    }

    public function test_canceling_sends_its_reason_and_a_refusal_opens_the_box_again_with_it(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/cancellation', 200, self::managed(['state' => 'canceled'], ['cancellation' => ['canceledAt' => self::at('now'), 'reason' => 'The instructor is ill.']]));
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/cancellation', 409, self::refused('eventEnded', 'This event is over, so it is not canceled.'));
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $this->post('/admin/events/'.self::EVENT.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'reason' => 'The instructor is ill.'])->assertSessionHas('admin.done', 'The event was canceled.');
        $this->post('/admin/events/'.self::EVENT.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'reason' => 'Again.'])->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $this->assertSame(['reason' => 'The instructor is ill.'], $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/cancellation')[0]['body']);
        $page->assertSee('This event is over, so it is not canceled.')->assertSee('id="cancelEvent" data-mh-confirm-action  data-testid="cancelBox"   open', false);
    }

    public function test_repeat_says_how_many_events_it_makes_before_the_press_and_then_makes_them(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        // The last day of a month is the last such weekday of it.
        $starts = CarbonImmutable::now(self::ZONE)->modify('last day of next month')->setTime(18, 0)->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');
        $weekday = strtoupper(substr(CarbonImmutable::parse($starts)->setTimezone(self::ZONE)->format('D'), 0, 2));
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published'], ['meetings' => [['id' => self::MEETING, 'etag' => '"rfdb290a91ce05945ebb714c029ed42ae"', 'startsAt' => $starts, 'endsAt' => $starts, 'day' => substr($starts, 0, 10)]]]));
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeats', 201, ['items' => [self::managed(), self::managed()]]);

        $form = $this->get('/admin/events/'.self::EVENT.'/repeats/new');
        $review = $this->post('/admin/events/'.self::EVENT.'/repeats/review', ['pattern' => 'everyWeeks', 'weeks' => '1', 'times' => '51']);
        $made = $this->post('/admin/events/'.self::EVENT.'/repeats', ['idempotencyKey' => self::KEY, 'pattern' => 'monthlyLastWeekday', 'weeks' => '3', 'times' => '2']);

        self::assertAdminPage($form);
        $form->assertSee('Every so many weeks')->assertSee('Each month on the same weekday')->assertSee('Each month on the last such weekday')->assertSee('data-mh-modal-body', false);
        self::assertAdminPage($review);
        $review->assertSee('data-mh-modal-body', false)->assertSee('This creates 51 more events, every week, after this one.')->assertSee('Create 51 events')->assertSee('Each starts as this one stands now: published.');
        $review->assertSee('name="times" value="51"', false)->assertSee('name="weeks" value="1"', false)->assertSee('name="pattern" value="everyWeeks"', false);
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', (string) $review->getContent());
        $made->assertRedirect('http://localhost/admin/events/'.self::EVENT)->assertSessionHas('admin.done', '2 more events were created.');
        $call = $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/repeats')[0];
        $this->assertSame(['recurrence' => ['frequency' => 'monthly', 'byDay' => ['-1'.$weekday], 'count' => 3]], $call['body'], 'Weeks are sent for every so many weeks alone, and the count holds the event repeated.');
        $this->assertSame(self::KEY, $call['headers']['Idempotency-Key']);
    }

    public function test_each_month_on_the_same_weekday_is_sent_as_the_first_meetings_numbered_weekday(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        // The first such weekday of a month, a day from one to seven.
        $local = CarbonImmutable::now(self::ZONE)->modify('first day of next month')->setTime(18, 0);
        $starts = $local->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([], ['meetings' => [['id' => self::MEETING, 'etag' => '"rfdb290a91ce05945ebb714c029ed42ae"', 'startsAt' => $starts, 'endsAt' => $starts, 'day' => substr($starts, 0, 10)]]]));
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeats', 201, ['items' => [self::managed()]]);

        $review = $this->post('/admin/events/'.self::EVENT.'/repeats/review', ['pattern' => 'monthlySameWeekday', 'times' => '1']);
        $this->post('/admin/events/'.self::EVENT.'/repeats', ['idempotencyKey' => self::KEY, 'pattern' => 'monthlySameWeekday', 'times' => '1'])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $review->assertSee('This creates one more event, each month on the same weekday of the month, after this one.')->assertSee('name="pattern" value="monthlySameWeekday"', false);
        $this->assertSame(['recurrence' => ['frequency' => 'monthly', 'byDay' => ['1'.strtoupper(substr($local->format('D'), 0, 2))], 'count' => 2]], $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/repeats')[0]['body']);
    }

    public function test_a_repeat_the_server_refuses_comes_back_to_the_repeat_form_in_its_words(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeats', 422, self::refused('eventIncomplete', 'This event has no meeting to repeat.', ['meetings' => 'It needs a meeting to repeat.']));

        $response = $this->post('/admin/events/'.self::EVENT.'/repeats', ['idempotencyKey' => self::KEY, 'pattern' => 'everyWeeks', 'weeks' => '2', 'times' => '3']);
        $this->assertBackWithRefusal($response, 'http://localhost/admin/events/'.self::EVENT.'/repeats/new', 'This event has no meeting to repeat.');
        $this->post('/admin/events/'.self::EVENT.'/repeats/review', ['pattern' => 'everyWeeks', 'times' => 'many'])->assertRedirect('http://localhost/admin/events/'.self::EVENT.'/repeats/new');

        $this->assertSame(['times' => 'Give a whole number, or leave it empty.', 'weeks' => 'Give how many weeks apart.'], session('admin.refusal')['fields']);
        $this->assertSame(['recurrence' => ['frequency' => 'weekly', 'interval' => 2, 'count' => 4]], $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/repeats')[0]['body']);
    }

    /**
     * A local time the clocks skip in the organization's zone, as a date-and-time field sends it: half
     * an hour into the next hour the clocks go forward, found from the zone's own changes from now on.
     */
    private static function skipped(): string
    {
        $zone = new \DateTimeZone(self::ZONE);
        $now = time();
        foreach ($zone->getTransitions($now, $now + 400 * 86400) ?: [] as $index => $transition) {
            if ($index > 0 && $transition['isdst'] === true) {
                return gmdate('Y-m-d\TH:i', $transition['ts'] + $transition['offset'] - 3600 + 1800);
            }
        }
        self::fail('The zone changes its clocks within a year.');
    }
}
