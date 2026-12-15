<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\RespondToModal;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The forms that make a session, change it, publish it and cancel it
 * (docs/design.md W-39, W-54, EVT-8, EVT-15): what each draws, what it sends the API, what it
 * leaves for the server to fill, and how a refusal comes back in the server's words on the form.
 */
final class SessionFormsTest extends SessionsScreenTestCase
{
    /** The key of a form row's id, which names the level the row keeps: a field of the form, no record. */
    private const string ROW_ID = 'id';

    private const string KEY = '0123456789abcdef0123456789abcdef';

    public function test_new_event_is_a_page_under_the_record_head_with_the_choices_the_api_gives(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessionAreas', 200, A::list([self::area(self::AREA, 'Area one'), self::area('AreaAreaAreaAreaArea02', 'Wood shop')]));
        $this->scriptChoices();

        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM);

        self::assertAdminPage($page);
        $page->assertDontSee('data-mh-modal-body', false)->assertSee('data-testid="eventForm"', false)->assertSee('data-testid="recordHead"', false);
        $page->assertSeeInOrder(['>Area one</option>', '>Wood shop</option>'], false)->assertDontSee('data-mh-combobox-source="http://localhost/admin/picks/programs"', false)->assertDontSee('data-testid="newProgramFields"', false);
        $page->assertDontSee('name="registration"', false)->assertSee('data-testid="programFactRegistration">Required: people register here', false);
        $page->assertSee('name="place[type]" value="" checked', false)->assertSee('<input type="hidden" name="private" value="0">', false);
        $this->assertDoesNotMatchRegularExpression('#name="private"[^>]*value="1"[^>]*checked#', (string) $page->getContent(), 'Private starts unticked.');
        $page->assertSee('name="note"', false);
        $page->assertDontSee('name="audience"', false)->assertDontSee('name="whoCanCome[audience]"', false)->assertDontSee('name="agreementsAsked"', false);
        $page->assertSee('<script src="/assets/formFits.js?v=', false);
        $page->assertDontSee('name="instructor', false)->assertSee('Cancel for a full refund');
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', (string) $page->getContent());
    }

    public function test_a_list_to_choose_from_that_the_api_refuses_is_offered_empty_beside_its_refusal(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessionAreas', 403, A::refusal('permissionMissing', 'You may not see the areas.', [], 'events.event.manage'));
        $this->scriptChoices();

        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk();

        $page->assertSee('You may not see the areas.')->assertDontSee('>Area one</option>', false)->assertSee('data-testid="whenAndWhere"', false);
    }

    public function test_both_forms_that_place_an_event_ask_the_events_list_of_areas_and_never_the_areas_list(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published']));

        $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk()->assertSee('>Area one</option>', false);
        $this->get('/admin/sessions/'.self::EVENT)->assertOk()->assertSee('>Area one</option>', false);

        $this->assertSame([['limit' => '200'], ['limit' => '200']], array_map(static fn (array $call): array => $call['query'], $this->api->callsTo('GET', '/api/v1/sessionAreas')));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/areas'));
    }

    public function test_book_an_area_is_the_same_form_with_private_and_an_area_chosen(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();

        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM.'&picked=1&hold=1')->assertOk();

        $page->assertSee('Book the area')->assertSee('only admins see it');
        $page->assertSee('name="private" value="1" checked', false)->assertDontSee('name="registration"', false);
        $page->assertSee('name="place[type]" value="area" checked', false)->assertSee('name="hold" value="1"', false);
    }

    public function test_start_from_this_one_names_the_event_and_chooses_nothing_so_the_server_fills_it(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());

        $page = $this->get('/admin/sessions/new?from='.self::EVENT)->assertOk();

        $page->assertSee('Starting from Safety class one')->assertSee('name="fromSessionId" value="'.self::EVENT.'"', false);
        $page->assertSee('As in the session it starts from');
        $page->assertSee('data-testid="programFacts"', false)->assertSee('name="programId" value="'.self::PROGRAM.'"', false)->assertDontSee('name="name"', false);
        $page->assertDontSee('name="registration"', false)->assertDontSee('data-testid="agreementsOverride"', false);
    }

    public function test_override_agreements_is_one_tick_unticked_on_a_new_program_that_sends_false_ticked_and_a_refusal_stands_at_it(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsProgramCreate);
        $this->scriptChoices();
        $fresh = (string) $this->get('/admin/sessions/new?program=new')->assertOk()->getContent();
        $tick = substr($fresh, (int) strpos($fresh, 'data-testid="agreementsOverride"'));
        $tick = substr($tick, 0, (int) strpos($tick, '</label>') + 8);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="agreementsAsked" value="1">\s*.*<input[^>]*type="checkbox"[^>]*name="agreementsAsked"[^>]*value="0"#s', $tick, 'A hidden yes, then the tick that sends no.');
        $this->assertDoesNotMatchRegularExpression('#<input[^>]*type="checkbox"[^>]*name="agreementsAsked"[^>]*checked#', $tick, 'Unticked on a new program.');
        $this->assertStringContainsString('Override Agreements, ask for none', $tick);
        $words = 'A program that asks agreements takes no guests.';
        $this->api->respond('POST', '/api/v1/programs', 400, self::refused('invalidArgument', $words, ['agreementsAsked' => $words]));

        $this->post('/admin/sessions/new', ['programId' => 'new', 'name' => 'Open night', 'agreementsAsked' => '0'])
            ->assertRedirect('http://localhost/admin/sessions/new');
        $page = $this->get('/admin/sessions/new')->assertOk();

        $this->assertFalse($this->api->callsTo('POST', '/api/v1/programs')[0]['body']['agreementsAsked'] ?? null, 'Ticked, the program asks none.');
        $this->assertMatchesRegularExpression('#<input[^>]*type="checkbox"[^>]*name="agreementsAsked"[^>]*value="0"[^>]*checked#', (string) $page->getContent(), 'What was sent is drawn back.');
        $page->assertSeeInOrder(['Override Agreements, ask for none', 'The doors there still ask what they ask. A program that asks agreements takes no guests.', $words], false);
    }

    public function test_a_new_event_is_sent_with_its_times_read_where_the_organization_is_and_its_prices_in_minor_units(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsProgramCreate);
        $starts = self::at('+3 days');
        $ends = self::at('+3 days +2 hours');
        $this->api->respond('POST', '/api/v1/programs', 201, ['etag' => '"r57052820333d1822a4603f9184b52f52"', ...self::program(self::EVENT_PROGRAM, 'Safety evening'), 'type' => 'event']);
        $this->api->fallback('GET', '/api/v1/programs/'.self::EVENT_PROGRAM, 200, ['etag' => '"r57052820333d1822a4603f9184b52f52"', ...self::program(self::EVENT_PROGRAM, 'Safety evening'), 'type' => 'event']);
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());

        $this->post('/admin/sessions/new', [
            'name' => 'Safety evening', 'programId' => 'new', 'description' => '', 'categoryIds' => [self::CATEGORY],
            'whoCanCome' => ['audience' => 'everyone'], 'agreementsAsked' => '1',
            'pricingLevels' => [[self::ROW_ID => '', 'name' => '', 'memberPrice' => '20', 'nonmemberPrice' => '35.50', 'materialsFee' => '']], 'seats' => '6',
        ])->assertRedirect('http://localhost/admin/sessions/new?program='.self::EVENT_PROGRAM.'&picked=1');
        $this->post('/admin/sessions', [
            'idempotencyKey' => self::KEY, 'programId' => self::EVENT_PROGRAM, 'private' => '0', 'note' => 'Bring shoes.',
            'place' => ['type' => 'area', 'onlineLink' => 'https://x.example.org', 'words' => 'Not sent'],
            'startsAt' => self::typed($starts), 'endsAt' => self::typed($ends), 'areas' => [
                ['areaId' => self::AREA, 'startsAt' => self::typed($starts), 'endsAt' => self::typed(self::at('+3 days +1 hour'))],
                ['areaId' => 'AreaAreaAreaAreaArea02', 'startsAt' => '', 'endsAt' => ''],
                ['areaId' => '', 'startsAt' => '', 'endsAt' => ''],
            ],
        ])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT)->assertSessionMissing('admin.done');

        $program = $this->api->callsTo('POST', '/api/v1/programs')[0];
        $this->assertSame([
            'name' => 'Safety evening', 'type' => 'event', 'pricingLevels' => [['memberPrice' => ['amount' => 2000, 'currency' => 'USD'], 'nonmemberPrice' => ['amount' => 3550, 'currency' => 'USD']]], 'seats' => 6,
            'categoryIds' => [self::CATEGORY], 'agreementsAsked' => true, 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => []],
        ], $program['body'], 'The program\'s facts, its prices in minor units, go with the program.');
        $call = $this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions')[0];
        $this->assertSame(self::KEY, $call['headers']['Idempotency-Key']);
        $this->assertSame([
            'startsAt' => substr($starts, 0, 16).':00Z',
            'private' => false, 'note' => 'Bring shoes.', 'place' => ['type' => 'area'],
            'endsAt' => substr($ends, 0, 16).':00Z', 'areas' => [
                ['areaId' => self::AREA, 'startsAt' => substr($starts, 0, 16).':00Z', 'endsAt' => substr(self::at('+3 days +1 hour'), 0, 16).':00Z'],
                ['areaId' => 'AreaAreaAreaAreaArea02'],
            ],
        ], $call['body'], 'The session is sent its times read where the organization is, and none of its program\'s facts.');
    }

    public function test_picking_a_program_fills_nothing_here_and_every_empty_field_is_sent_as_no_value(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 201, self::managed());

        $this->post('/admin/sessions', [...self::startTyped(),
            'idempotencyKey' => self::KEY, 'name' => 'Typed with script off', 'title' => 'Typed with script off', 'programId' => self::PROGRAM, 'description' => 'Not sent', 'categoryIds' => [self::CATEGORY],
            'whoCanCome' => ['audience' => 'members'], 'agreementsAsked' => '0',
            'pricingLevels' => [['memberPrice' => '', 'nonmemberPrice' => '', 'materialsFee' => '']], 'seats' => '', 'place' => ['type' => ''], 'endsAt' => '',
        ])->assertRedirect();

        $this->assertSame(['startsAt' => self::newStart()], $this->api->callsTo('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions')[0]['body'], 'A session is sent none of its program\'s facts.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/programs'), 'No program is made for a program chosen.');
    }

    public function test_a_session_started_from_another_sends_the_one_it_starts_from_under_its_program(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());

        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::EVENT_PROGRAM, 'fixedProgram' => self::EVENT_PROGRAM, 'fromSessionId' => self::EVENT])->assertRedirect();

        $this->assertSame(['startsAt' => self::newStart(), 'fromSessionId' => self::EVENT], $this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions')[0]['body']);
    }

    public function test_a_new_program_for_members_is_sent_no_nonmembers_price_and_one_nobody_registers_for_says_so(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsProgramCreate);
        $this->api->fallback('POST', '/api/v1/programs', 201, ['etag' => '"r3998223df40c9cf3e12c29f684c55dc1"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);
        $prices = [['memberPrice' => '5', 'nonmemberPrice' => '10', 'materialsFee' => '2']];

        $this->post('/admin/sessions/new', ['programId' => 'new', 'name' => 'Open night', 'registration' => 'none', 'pricingLevels' => $prices, 'seats' => '8'])->assertRedirect();
        $this->post('/admin/sessions/new', ['programId' => 'new', 'name' => 'Members class', 'whoCanCome' => ['audience' => 'members'], 'registration' => 'here', 'pricingLevels' => $prices])->assertRedirect();

        $programs = array_column($this->api->callsTo('POST', '/api/v1/programs'), 'body');
        $this->assertSame(['name' => 'Open night', 'type' => 'event', 'pricingLevels' => [['memberPrice' => ['amount' => 500, 'currency' => 'USD'], 'nonmemberPrice' => ['amount' => 1000, 'currency' => 'USD'], 'materialsFee' => ['amount' => 200, 'currency' => 'USD']]], 'seats' => 8, 'registration' => 'none'], $programs[0], 'How people register is the program\'s.');
        $this->assertSame(['name' => 'Members class', 'type' => 'event', 'pricingLevels' => [['memberPrice' => ['amount' => 500, 'currency' => 'USD'], 'materialsFee' => ['amount' => 200, 'currency' => 'USD']]], 'registration' => 'here', 'whoCanCome' => ['audience' => 'members', 'ageLines' => []]], $programs[1], 'A program for members is sent no nonmember\'s price.');
    }

    public function test_a_new_event_with_no_start_is_refused_on_its_field_and_nothing_is_sent(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();

        $this->post('/admin/sessions', ['idempotencyKey' => self::KEY, 'programId' => self::PROGRAM, 'startsAt' => '', 'endsAt' => ''])
            ->assertRedirect('http://localhost/admin/sessions/new?program='.self::PROGRAM);
        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/sessions'));
        $page->assertSee('Give when it starts.');
        $this->assertMatchesRegularExpression('/is-invalid" id="session-startsAt"/', (string) $page->getContent());
    }

    public function test_a_time_the_clocks_skip_is_refused_on_its_field_and_nothing_is_sent(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();

        $this->post('/admin/sessions', ['idempotencyKey' => self::KEY, 'programId' => self::PROGRAM, 'note' => 'Open night', 'startsAt' => self::skipped(), 'endsAt' => ''])
            ->assertRedirect('http://localhost/admin/sessions/new?program='.self::PROGRAM);
        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/programs'), 'Neither the program nor the session is sent.');
        $page->assertSee('Give a time outside the hour the clocks skip.');
        $this->assertMatchesRegularExpression('/is-invalid" id="session-startsAt"/', (string) $page->getContent());
        $page->assertSee('value="'.self::skipped().'"', false)->assertSee('Open night</textarea>', false);
    }

    public function test_an_amount_that_is_not_one_is_refused_on_its_field(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();

        $this->post('/admin/sessions/new', ['programId' => 'new', 'name' => 'Open night', 'pricingLevels' => [['memberPrice' => '20.555']], 'seats' => 'six'])
            ->assertRedirect('http://localhost/admin/sessions/new');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/programs'));
        $this->assertSame(['pricingLevels.0.memberPrice' => 'Enter an amount, with at most 2 decimal places, or leave it empty.', 'seats' => 'Give a whole number, or leave it empty.'], session('admin.refusal')['fields']);
    }

    public function test_an_area_another_event_holds_is_drawn_on_the_form_in_the_servers_words_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();
        $words = 'Area one is held then by Open night, from 19:00 to 22:00.';
        $this->api->respond('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 409, self::refused('areaClash', $words, ['startsAt' => $words]));

        $response = $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::PROGRAM, 'note' => 'Safety class one', 'place' => ['type' => 'area'], 'areas' => [['areaId' => self::AREA]]]);

        $response->assertRedirect('http://localhost/admin/sessions/new?program='.self::PROGRAM);
        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk();

        $page->assertSee($words)->assertSee('Safety class one</textarea>', false)->assertSee('name="place[type]" value="area" checked', false);
        $this->assertMatchesRegularExpression('/is-invalid" id="session-startsAt"/', (string) $page->getContent());
    }

    public function test_a_form_saved_in_the_modal_is_answered_as_the_script_reads_it(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 201, self::managed());

        $this->withHeader(RespondToModal::HEADER, '1')->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::PROGRAM])
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/sessions/'.self::EVENT);
    }

    public function test_a_classs_change_form_asks_only_what_is_its_own_and_draws_its_programs_facts_read_only(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $drawn = ['title' => 'Safety class one', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'programId' => self::PROGRAM,
            'private' => '0', 'registration' => 'here', 'agreementsAsked' => '1', 'note' => ''];
        $class = [...$drawn, 'type' => 'class', 'drawn' => $drawn, 'etag' => self::EVENT_TAG];

        $page = $this->get('/admin/sessions/'.self::EVENT);
        $this->patch('/admin/sessions/'.self::EVENT, $class)->assertSessionHas('admin.done', 'Nothing changed');
        $this->patch('/admin/sessions/'.self::EVENT, [...$class, 'title' => 'Typed anyway', 'whoCanCome' => ['audience' => 'members'], 'note' => 'Bring gloves.', 'seats' => '', 'pricingLevels' => [['memberPrice' => '0', 'nonmemberPrice' => '35.00', 'materialsFee' => '5']]])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT)->assertSessionHas('admin.done', 'Session saved');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSee('<input type="hidden" name="private" value="0">', false);
        $page->assertSee('data-testid="programFacts"', false)->assertSee('href="http://localhost/admin/programs/'.self::PROGRAM.'"', false)->assertSee('data-testid="openProgram"', false);
        foreach (['name="title"', 'name="description"', 'name="categoryIds[]"', 'name="whoCanCome[audience]"', 'name="agreementsAsked"', 'name="pricingLevels[', 'name="seats"', 'name="drawn[pricingLevels]', 'name="drawn[seats]"'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, 'A class\'s form offers none of its program\'s facts: '.$absent);
        }
        $calls = $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT);
        $this->assertCount(1, $calls);
        $this->assertSame(['note' => 'Bring gloves.'], $calls[0]['body'], 'A class is sent none of its program\'s prices or seats, whatever the form held.');
    }

    public function test_the_session_page_of_an_event_program_shows_the_program_as_words_and_its_facts_read_only_and_sends_none_of_them(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        // The session answers its program's facts, read from the program at each answer.
        $session = self::managed([], ['type' => 'event', 'program' => ['id' => self::EVENT_PROGRAM, 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'title' => 'Open evening', 'description' => 'Bring a project, or come for one.']);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('GET', '/api/v1/programs/'.self::EVENT_PROGRAM, 200, ['etag' => '"rf66a162ce6318d40111c027e7c724232"', ...self::program(self::EVENT_PROGRAM, 'Open evening'), 'type' => 'event', 'description' => 'Bring a project, or come for one.', 'descriptionText' => 'Bring a project, or come for one.',
            'categories' => [['id' => self::CATEGORY, 'etag' => '"rf023864607d53f00340f6bac6272fba5"', 'name' => 'Sample category']]]);
        $drawn = ['private' => '0', 'registration' => 'here', 'note' => ''];
        $form = [...$drawn, 'drawn' => $drawn, 'etag' => self::EVENT_TAG];

        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'title' => 'Typed anyway', 'categoryIds' => [self::CATEGORY], 'whoCanCome' => ['audience' => 'members'], 'agreementsAsked' => '0', 'seats' => '9',
            'pricingLevels' => [['memberPrice' => '5']]])->assertSessionHas('admin.done', 'Nothing changed');

        $words = InPlace::part($html, 'eventDetails');
        $this->assertStringContainsString('href="http://localhost/admin/programs/'.self::EVENT_PROGRAM.'" data-testid="programLink">Open evening</a>', $words, 'The program by name, a link to its page.');
        $this->assertStringNotContainsString('data-testid="programChoice"', $html, 'No choice of program on a session that exists.');
        $facts = substr($html, (int) strpos($html, 'data-testid="programFacts"'));
        $facts = substr($facts, 0, (int) strpos($facts, '</section>'));
        $this->assertStringContainsString('Every session of it reads these. Change them on the program.', $facts);
        $this->assertStringContainsString('data-testid="programFactType">Event · Sample category</dd>', $facts, 'Type and categories on one line.');
        $this->assertStringContainsString('Bring a project, or come for one.', $facts);
        $this->assertStringContainsString('data-testid="programFactRegistration">Required: people register here</dd>', $facts);
        $this->assertStringContainsString('data-testid="openProgram"', $facts, 'Open the program.');
        foreach (['name="title"', 'name="name"', 'name="description"', 'name="categoryIds[]"', 'name="whoCanCome[audience]"', 'name="agreementsAsked"', 'name="pricingLevels[', 'name="seats"', 'name="itemIds[]"'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, 'The program\'s facts are read only: '.$absent);
        }
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'None of the program\'s facts is sent, whatever the form held.');
    }

    public function test_a_levels_switch_off_sends_its_number_and_on_sends_none_and_the_total_row_sends_the_programs_seats(): void
    {
        $this->holding(PermissionKey::EventsProgramCreate, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->fallback('POST', '/api/v1/programs', 201, ['etag' => '"rf66a162ce6318d40111c027e7c724232"', ...self::program(self::EVENT_PROGRAM, 'Open evening'), 'type' => 'event']);
        $this->api->fallback('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());
        $new = (string) $this->get('/admin/sessions/new?program=new')->getContent();
        $typed = ['name' => 'Open evening', 'programId' => 'new', 'seats' => '6'];
        $row = static fn (string $name, string $price, string $noLimit): array => [self::ROW_ID => '', 'name' => $name, 'memberPrice' => $price, 'noLimit' => $noLimit, 'limit' => '4'];

        foreach ([['1', '0', '1'], ['0', '1', '1'], ['1', '1', '1']] as [$total, $regular, $vip]) {
            $this->post('/admin/sessions/new', [...$typed, 'seatsNoLimit' => $total, 'pricingLevels' => [$row('Regular', '20', $regular), $row('VIP', '40', $vip)]])->assertRedirect();
        }

        $this->assertStringNotContainsString('name="seatLimit"', $new, 'No select of how seats are limited.');
        $this->assertMatchesRegularExpression('#<tr data-mh-seats-total data-testid="totalSeats"\s+hidden\s*>#', $new, 'A new program has no level yet, so no total row is shown.');
        $sent = array_map(static fn (array $call): array => array_intersect_key(is_array($call['body']) ? $call['body'] : [], ['seats' => true, 'pricingLevels' => true]), $this->api->callsTo('POST', '/api/v1/programs'));
        $this->assertSame([
            ['pricingLevels' => [['name' => 'Regular', 'limit' => 4, 'memberPrice' => ['amount' => 2000, 'currency' => 'USD']], ['name' => 'VIP', 'memberPrice' => ['amount' => 4000, 'currency' => 'USD']]]],
            ['pricingLevels' => [['name' => 'Regular', 'memberPrice' => ['amount' => 2000, 'currency' => 'USD']], ['name' => 'VIP', 'memberPrice' => ['amount' => 4000, 'currency' => 'USD']]], 'seats' => 6],
            ['pricingLevels' => [['name' => 'Regular', 'memberPrice' => ['amount' => 2000, 'currency' => 'USD']], ['name' => 'VIP', 'memberPrice' => ['amount' => 4000, 'currency' => 'USD']]]],
        ], $sent, 'A level\'s switch off sends its number and on sends none; the total\'s switch off sends the program\'s seats, on sends none.');
    }

    public function test_the_change_form_asks_the_guests_each_person_may_bring_and_sends_them_only_where_changed(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $general = self::managed([], ['type' => 'event', 'program' => ['id' => 'EventProgramEventProgr01', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'title' => 'Open evening', 'guestLimit' => 2]);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $general);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $general);
        $drawn = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'programId' => 'none',
            'private' => '0', 'registration' => 'here', 'seats' => '6', 'guestLimit' => '2', 'pricingLevels' => '', 'agreementsAsked' => '1', 'note' => ''];
        $form = [...$drawn, 'categoryIds' => [self::CATEGORY], 'drawn' => $drawn, 'etag' => self::EVENT_TAG];

        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->getContent();
        $this->patch('/admin/sessions/'.self::EVENT, $form)->assertSessionHas('admin.done', 'Nothing changed');
        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'guestLimit' => '4']);

        $this->assertStringContainsString('Guests each person may bring', $html);
        $this->assertMatchesRegularExpression('#name="guestLimit"[^>]*value="2"|value="2"[^>]*name="guestLimit"#', $html);
        $this->assertSame([['guestLimit' => 4]], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'));
    }

    public function test_the_change_form_draws_the_sessions_terms_as_one_table_and_sends_those_changed_in_whole_hours_and_an_emptied_one_as_null(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $general = self::managed([], ['type' => 'event', 'program' => ['id' => 'EventProgramEventProgr01', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'title' => 'Open evening', 'registrationClosesHoursBefore' => 0, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100]);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $general);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $general);
        $drawn = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'programId' => 'none',
            'private' => '0', 'registration' => 'here', 'seats' => '6', 'pricingLevels' => '', 'agreementsAsked' => '1', 'note' => '',
            'registrationClosesHoursBefore' => '0', 'cancelHoursBefore' => '24', 'cancellationFeePercent' => '100'];
        $form = [...$drawn, 'categoryIds' => [self::CATEGORY], 'drawn' => $drawn, 'etag' => self::EVENT_TAG,
            'registrationClosesHoursBefore' => ['amount' => '2', 'unit' => 'days'], 'cancelHoursBefore' => ['amount' => '1', 'unit' => 'days'], 'cancellationFeePercent' => ''];

        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->getContent();
        $this->patch('/admin/sessions/'.self::EVENT, $form);

        $this->assertMatchesRegularExpression('#name="cancelHoursBefore\[amount\]"\s+value="1"#', $html);
        $this->assertStringContainsString('name="drawn[registrationClosesHoursBefore]" value="0"', $html);
        $this->assertMatchesRegularExpression('#Before the session starts.*Registration closes.*Cancel for a full refund.*Cancellation fee after deadline#s', $html);
        $this->assertStringNotContainsString('name="keepsMaterialsFee"', $html, 'Switch pricing level and Refund materials fee are the program\'s.');
        $this->assertStringNotContainsString('name="pricingLevelChangeHoursBefore', $html);
        $body = array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body')[0] ?? [];
        $this->assertIsArray($body);
        ksort($body);
        $this->assertSame(['cancellationFeePercent' => null, 'registrationClosesHoursBefore' => 48], $body,
            'Each row typed otherwise is sent in whole hours, and one emptied as null.');
    }

    public function test_use_the_programs_terms_is_on_where_the_session_takes_its_programs_and_turned_on_sends_the_programs_three(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"r8f06b96343387a4826b92ce850759d69"', ...self::program(self::PROGRAM, 'Sample program'), 'registrationClosesHoursBefore' => 0, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100]);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed([], ['registrationClosesHoursBefore' => 0, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100]));
        $same = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed([], ['registrationClosesHoursBefore' => 48, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100]));
        $own = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $form = self::editAsDrawn($own);
        // Turned on, its rows are disabled, so the browser sends none of them.
        unset($form['registrationClosesHoursBefore'], $form['cancelHoursBefore'], $form['cancellationFeePercent']);

        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'followsOrganizationSettings' => '1'])->assertSessionHas('admin.done', 'Session saved');

        $this->assertMatchesRegularExpression('#name="followsOrganizationSettings" value="1"[^>]*checked[^>]*data-testid="termsFollowProgram"#', $same, 'On where the session\'s three equal the program\'s.');
        $this->assertDoesNotMatchRegularExpression('#name="followsOrganizationSettings" value="1"[^>]*checked#', $own, 'Off where the session has its own.');
        $this->assertStringContainsString('Use the program&#039;s terms', $own);
        $this->assertStringContainsString('The program&#039;s are: closes at the start · full refund until a day before · 100% after.', $own, 'The line under the switch says the program\'s.');
        $this->assertSame([['cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'registrationClosesHoursBefore' => 0]], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'), 'Turned on, the program\'s three as they stand now.');
    }

    public function test_when_a_seat_frees_follows_the_organizations_way_behind_its_switch_and_is_sent_only_as_the_switch_says(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->fallback('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());
        $own = self::managed(['waitlistModeOwn' => true], ['type' => 'event', 'program' => ['id' => 'EventProgramEventProgr01', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'title' => 'Open evening', 'waitlistMode' => 'inTurn']);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $own);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $own);
        $created = ['idempotencyKey' => self::KEY, 'programId' => self::EVENT_PROGRAM,
            'private' => '0', 'registration' => 'here', 'place' => ['type' => ''], 'startsAt' => self::typed(self::at('+3 days')), 'endsAt' => ''];
        $drawn = ['title' => 'Open evening', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'programId' => 'none',
            'private' => '0', 'registration' => 'here', 'seats' => '6', 'guestLimit' => '0', 'waitlistMode' => 'inTurn', 'waitlistFollowsOrganizationSettings' => '0', 'pricingLevels' => '', 'agreementsAsked' => '1', 'note' => ''];

        $new = (string) $this->get('/admin/sessions/new?program='.self::PROGRAM)->getContent();
        $ownPage = (string) $this->get('/admin/sessions/'.self::EVENT)->getContent();
        $this->post('/admin/sessions', [...$created, 'waitlistFollowsOrganizationSettings' => '1']);
        $this->post('/admin/sessions', [...$created, 'waitlistFollowsOrganizationSettings' => '0', 'waitlistMode' => 'everyone']);
        $this->patch('/admin/sessions/'.self::EVENT, ['etag' => self::EVENT_TAG, ...$drawn, 'categoryIds' => [self::CATEGORY], 'waitlistFollowsOrganizationSettings' => '1', 'drawn' => $drawn]);

        $this->assertMatchesRegularExpression('#name="waitlistFollowsOrganizationSettings"[^>]*checked#', $new, 'A new session follows the organization\'s way.');
        $this->assertStringContainsString('data-mh-enabled-when="waitlistFollowsOrganizationSettings:" disabled', $new, 'While it follows, the choices are disabled.');
        $this->assertStringContainsString('name="waitlistMode" value="everyone" checked', $new, 'They show the organization\'s way.');
        $this->assertStringContainsString('Set on the Session settings page; switch it off to set this session\'s own. Guests are always this session\'s own.', $new);
        $this->assertDoesNotMatchRegularExpression('#name="waitlistFollowsOrganizationSettings"[^>]*checked#', $ownPage, 'A session that states its own way is drawn off the switch.');
        $this->assertStringContainsString('name="waitlistMode" value="inTurn" checked', $ownPage);
        $this->assertStringNotContainsString('data-mh-enabled-when="waitlistFollowsOrganizationSettings:" disabled', $ownPage);
        $this->assertSame([false, 'everyone'], array_map(static fn (array $call): string|false => is_array($call['body']) && array_key_exists('waitlistMode', $call['body']) ? $call['body']['waitlistMode'] : false, $this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions')), 'Following, a new session sends none; off, its choice.');
        $this->assertSame([['waitlistMode' => null]], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'), 'Switched on where it stated its own, it is sent as following.');
    }

    public function test_a_published_event_is_not_offered_private_keeps_its_program_and_a_refusal_comes_back_to_the_form(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]));
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 422, self::refused('privateNotPublished', 'A published session is never made private.', ['private' => 'Cancel it instead.']));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $response = $this->patch('/admin/sessions/'.self::EVENT, ['etag' => self::EVENT_TAG, 'private' => '1', 'registration' => 'here', 'type' => 'class', 'drawn' => ['private' => '0']]);

        $page->assertDontSee('name="private"', false)->assertSee('data-testid="programLink"', false)->assertDontSee('name="programId"', false);
        $this->assertBackWithRefusal($response, 'http://localhost/admin/sessions/'.self::EVENT, 'A published session is never made private.');
    }

    public function test_publishing_an_event_that_lacks_something_draws_what_it_lacks_on_its_page(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/publish', 422, self::refused('sessionIncomplete', 'This session lacks what publishing it needs.', [
            'place' => 'It needs a location.', 'pricingLevels.0.nonmemberPrice' => 'It is for everyone and people register here, so it needs a nonmember\'s price, zero where it is free.',
        ]));

        $this->post('/admin/sessions/'.self::EVENT.'/publication', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $this->assertSame(self::KEY, $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/publish')[0]['headers']['Idempotency-Key']);
        $page->assertSee('data-testid="publishRefused"', false)->assertSee('This session lacks what publishing it needs.')->assertSee('It needs a location.');
        $page->assertSee('so it needs a nonmember&#039;s price', false);
    }

    public function test_publishing_goes_back_to_the_event_and_says_it_is_on_the_calendar(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/publish', 200, self::managed(['state' => 'published']));

        $this->post('/admin/sessions/'.self::EVENT.'/publication', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT)->assertSessionHas('admin.done', 'Session published');
    }

    public function test_canceling_sends_its_reason_and_a_refusal_opens_the_box_again_with_it(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/cancel', 200, self::managed(['state' => 'canceled'], ['cancellation' => ['canceledAt' => self::at('now'), 'reason' => 'The instructor is ill.']]));
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/cancel', 409, self::refused('sessionEnded', 'This session is over, so it is not canceled.'));
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());

        $this->post('/admin/sessions/'.self::EVENT.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'reason' => 'The instructor is ill.'])->assertSessionMissing('admin.done');
        $this->post('/admin/sessions/'.self::EVENT.'/cancellation', ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'reason' => 'Again.'])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $this->assertSame(['reason' => 'The instructor is ill.'], $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/cancel')[0]['body']);
        $page->assertSee('This session is over, so it is not canceled.')->assertSee('id="cancelSession" data-mh-confirm-action  data-testid="cancelBox"   open', false);
    }
}
