<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\SessionTermsAnswers;
use Tests\Support\PricingLevelAnswers;

/**
 * The session forms where a session follows its program (docs/design.md EVT-1, EVT-15, EVT-29): a
 * session's page draws its program's prices, materials fee, seats and length read only in the card Set on
 * the program, with a link to the program, and sends none of them; New session for a program known asks
 * none of what is its program's, and the session's own terms start as its program's behind Use the
 * program's terms; and its start and end are asked as "Date and time".
 */
final class ClassFormsTest extends SessionsScreenTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    public function test_a_classs_page_draws_its_programs_prices_and_seats_read_only_from_one_read_of_the_program_in_its_rounds(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        // A class that follows its program is answered its program's levels, seats and duration.
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed([], ['seats' => ['limit' => null, 'left' => null, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null], 'pricingLevels' => PricingLevelAnswers::one(['amount' => 2000, 'currency' => 'USD'], null, ['amount' => 1250, 'currency' => 'USD'])]));
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::program(self::PROGRAM, 'Sample program'), 'pricingLevels' => PricingLevelAnswers::one(['amount' => 2000, 'currency' => 'USD'], null, ['amount' => 1250, 'currency' => 'USD'])]);

        $page = $this->get('/admin/sessions/'.self::EVENT);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['data-testid="programFacts"', 'Price', '$20.00 member · Not set nonmember · $12.50 materials', 'Seats', 'No limit', 'Length', '2 hours', 'data-testid="openProgram"', 'Open the program'], false);
        $page->assertSee('Every session of it reads these. Change them on the program.', false)->assertSee('name="guestLimit"', false);
        $page->assertDontSee('data-testid="ownPricesAndSeats"', false)->assertDontSee('name="pricingLevels[', false)->assertDontSee('name="seats"', false);
        $this->assertSame(
            ['/api/v1/tokens/current', '/api/v1/sessions/'.self::EVENT, '/api/v1/programs/'.self::PROGRAM, '/api/v1/sessionAreas', '/api/v1/sessionPublishers', '/api/v1/sessions/'.self::EVENT.'/checkInTablets'],
            array_column($this->api->callsBesideTheOrganization(), 'path'),
            'The class\'s page reads its program once, and nothing about the session before the session.',
        );
        $this->assertSame([['readOrganization', 'readSession'], ['readProgram', 'listSessionAreas', 'listSessionPublishers', 'listSessionCheckInTablets']], $this->api->sentTogether, 'The session with the organization; once the session is read, what its fields and its cards need goes together, in one round.');
    }

    public function test_a_class_draws_what_it_runs_at_from_its_own_read_with_which_level_is_sold_out(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $levels = static fn (int $laptop, bool $soldOut): array => [
            PricingLevelAnswers::level(PricingLevelAnswers::ID, 'Standard', ['amount' => 2000, 'currency' => 'USD'], null, null, ['limit' => 4, 'soldOut' => false]),
            PricingLevelAnswers::level('LevelLevelLevelLevel02', 'Bring a laptop', ['amount' => $laptop, 'currency' => 'USD'], null, null, ['limit' => 2, 'soldOut' => $soldOut]),
        ];
        // A class that is over answers what it recorded; its program has changed since.
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['over' => true, 'recordedAt' => self::at('-1 hour')], ['pricingLevels' => $levels(2500, true)]));
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::program(self::PROGRAM, 'Sample program'), 'pricingLevels' => $levels(3000, false)]);

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertSeeInOrder(['data-testid="programFacts"', 'Bring a laptop', '25.00', 'data-testid="pricingLevelsSoldOut">Sold out: Bring a laptop.', 'Open the program'], false);
        $page->assertDontSee('30.00');
    }

    public function test_a_program_the_api_does_not_answer_is_drawn_as_its_refusal_in_place_of_its_prices(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 404, A::refusal('notFound', 'There is no such program.'));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertSee('There is no such program.')->assertDontSee('data-testid="programFactPrice"', false)->assertDontSee('name="pricingLevels[', false);
    }

    public function test_schedule_a_class_shows_the_programs_facts_prices_and_seats_read_only_and_asks_none_of_them(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::program(self::PROGRAM, 'Sample program'), 'description' => "What the program teaches.\n", 'descriptionText' => 'What the program teaches.', 'categories' => [['id' => self::CATEGORY, 'etag' => '"r2a5c3bc58f0d08a33370f33289c032d8"', 'name' => 'Sample category']]]);
        $this->scriptChoices();

        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM);

        self::assertAdminPage($page);
        $page->assertDontSee('data-testid="programChoice"', false)->assertDontSee('data-testid="newProgramFields"', false);
        $page->assertSee('<input type="hidden" name="programId" value="'.self::PROGRAM.'">', false);
        $page->assertSee('<a href="http://localhost/admin/programs/'.self::PROGRAM.'" data-testid="programLink">Sample program</a>', false);
        $page->assertSeeInOrder(['data-testid="programFacts"', 'data-testid="programFactType">Class · Sample category', 'What the program teaches.', 'data-testid="programFactPrice">$20.00 member · $35.00 nonmember', 'Open the program'], false);
        foreach (['name="title"', 'name="name"', 'name="description"', 'name="categoryIds[]"', 'name="whoCanCome[audience]"', 'name="agreementsAsked"', 'name="pricingLevels[', 'name="seats"', 'name="itemIds[]"'] as $asked) {
            $page->assertDontSee($asked, false);
        }
        $page->assertSee('name="guestLimit"', false)->assertSee('name="note"', false)->assertDontSee('name="registration"', false)->assertSee('name="private"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/programs/'.self::PROGRAM));
    }

    public function test_duplicate_of_a_class_shows_its_programs_facts_and_prices_while_its_program_is_kept_and_asks_none_of_them(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());

        $page = $this->get('/admin/sessions/new?from='.self::EVENT)->assertOk();

        $page->assertDontSee('<select class="form-select" id="session-programId"', false)->assertSee('<input type="hidden" name="programId" value="'.self::PROGRAM.'">', false);
        $page->assertSee('data-testid="programFacts"', false)->assertSee('data-testid="programFactPrice"', false)->assertSee('data-testid="programLink"', false);
        $page->assertDontSee('data-testid="newProgramFields"', false)->assertDontSee('name="name"', false)->assertDontSee('name="pricingLevels[', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/programs/'.self::PROGRAM));
    }

    public function test_the_pick_alone_offers_the_program_choice(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();

        $this->get('/admin/sessions/new')->assertOk()
            ->assertSee('data-testid="programChoice"', false)->assertSee('data-mh-combobox-source="http://localhost/admin/picks/programs"', false)
            ->assertDontSee('data-testid="programFacts"', false);
    }

    public function test_a_class_scheduled_or_chosen_is_sent_none_of_its_programs_facts_whatever_was_typed(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 201, self::managed());
        $this->api->respond('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 201, self::managed());
        $typed = [
            'idempotencyKey' => self::KEY, 'programId' => self::PROGRAM, 'registration' => 'here', 'title' => 'Typed first', 'description' => 'Typed too.',
            'categoryIds' => [self::CATEGORY], 'whoCanCome' => ['audience' => 'members'], 'agreementsAsked' => '0',
            'pricingLevels' => [['memberPrice' => '5', 'nonmemberPrice' => '10', 'materialsFee' => '2']], 'seats' => '8', 'guestLimit' => '1', 'note' => 'Bring a pencil.',
        ];

        $this->post('/admin/sessions', [...self::startTyped(), ...$typed])->assertRedirect();
        $this->post('/admin/sessions', [...self::startTyped(), ...$typed, 'type' => 'class', 'fromSessionId' => self::EVENT])->assertRedirect();

        $bodies = array_column($this->api->callsTo('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions'), 'body');
        $this->assertSame(['startsAt' => self::newStart(), 'note' => 'Bring a pencil.', 'guestLimit' => 1], $bodies[0]);
        $this->assertSame(['startsAt' => self::newStart(), 'note' => 'Bring a pencil.', 'guestLimit' => 1, 'fromSessionId' => self::EVENT], $bodies[1]);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/programs'));
    }

    public function test_a_new_session_starts_from_its_programs_terms_in_hours_or_days_and_sends_the_three_typed_once_switched_off(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::program(self::PROGRAM, 'Sample program'), 'cancelHoursBefore' => 48, 'cancellationFeePercent' => 75, 'registrationClosesHoursBefore' => 5]);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 201, self::managed());

        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM);
        $this->post('/admin/sessions', [...self::startTyped(),
            'idempotencyKey' => self::KEY, 'programId' => self::PROGRAM, 'registration' => 'here',
            'session' => ['registrationClosesHoursBefore' => ['amount' => '5', 'unit' => 'hours'], 'cancelHoursBefore' => ['amount' => '3', 'unit' => 'days'], 'cancellationFeePercent' => '75',
                'followsOrganizationSettings' => '0'],
        ])->assertRedirect();

        $page->assertSeeInOrder(['Registration and cancellation', 'A new session starts with the program&#039;s terms. Switch it off to set this session&#039;s own.', 'Use the program&#039;s terms', 'Before the session starts', 'Registration closes', 'Cancel for a full refund', 'Cancellation fee after deadline'], false);
        $page->assertDontSee('Switch pricing level')->assertDontSee('name="keepsMaterialsFee"', false);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#name="session\[registrationClosesHoursBefore\]\[amount\]"\s+value="5"#', $html);
        $this->assertMatchesRegularExpression('#name="session\[cancelHoursBefore\]\[amount\]"\s+value="2"#', $html);
        $this->assertMatchesRegularExpression('#<option value="days" selected(="")?>days</option>#', $html);
        $this->assertMatchesRegularExpression('#name="session\[followsOrganizationSettings\]"[^>]*checked#', $html, 'A new session starts with its program\'s terms.');
        $body = $this->api->callsTo('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions')[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame([5, 72, 75], [$body['registrationClosesHoursBefore'] ?? null, $body['cancelHoursBefore'] ?? null, $body['cancellationFeePercent'] ?? null]);
    }

    public function test_a_new_session_that_uses_its_programs_terms_sends_none_of_the_three(): void
    {
        $this->holding(PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionAreaView, PermissionKey::SystemSettingView);
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::program(self::PROGRAM, 'Sample program')]);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 201, self::managed());

        $html = (string) $this->get('/admin/sessions/new?program='.self::PROGRAM)->getContent();
        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::PROGRAM, 'registration' => 'here',
            'session' => ['followsOrganizationSettings' => '1', 'cancelHoursBefore' => ['amount' => '9', 'unit' => 'days']]])->assertRedirect();

        $this->assertMatchesRegularExpression('#name="session\[followsOrganizationSettings\]"[^>]*checked#', $html);
        $this->assertMatchesRegularExpression('#name="session\[cancelHoursBefore\]\[amount\]"\s+value="1"#', $html, 'A program that states none shows the setting, a day, in its row.');
        $this->assertSame(3, substr_count($html, 'data-mh-enabled-when="session[followsOrganizationSettings]:" disabled'), 'The three rows are disabled while it uses the program\'s.');
        $body = $this->api->callsTo('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions')[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame([], array_intersect_key($body, array_flip(['registrationClosesHoursBefore', 'cancelHoursBefore', 'cancellationFeePercent'])), 'None is sent, so the session starts with its program\'s terms.');
    }

    public function test_a_classs_form_follows_the_settings_where_its_read_leaves_its_terms_out_and_is_its_own_where_it_states_them(): void
    {
        $this->holding(PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::SystemSettingView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::program(self::PROGRAM, 'Sample program')]);
        // The organization's settings in force, as the session's answer gives them: a full refund until three days before.
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed([], ['effectiveTerms' => SessionTermsAnswers::inForce(['cancelHoursBefore' => 72])]));
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed([], ['cancelHoursBefore' => 48]));

        $follows = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();
        $own = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#name="followsOrganizationSettings"[^>]*checked#', $follows, 'A read that leaves the three out is a class that follows the settings.');
        $this->assertSame(3, substr_count($follows, 'data-mh-enabled-when="followsOrganizationSettings:" disabled'));
        $this->assertMatchesRegularExpression('#name="cancelHoursBefore\[amount\]"\s+value="3"#', $follows, 'The value in force the answer gives, three days, is shown in its row.');
        $this->assertSame([], array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => str_starts_with((string) $call['path'], '/api/v1/settings/')), 'No setting is read to draw the session.');
        $this->assertDoesNotMatchRegularExpression('#name="followsOrganizationSettings"[^>]*checked#', $own);
        $this->assertSame(0, substr_count($own, 'data-mh-enabled-when="followsOrganizationSettings:" disabled'));
        $this->assertMatchesRegularExpression('#name="cancelHoursBefore\[amount\]"\s+value="2"#', $own);
    }

    public function test_a_new_classs_when_a_seat_frees_follows_the_organizations_way_and_is_sent_its_own_once_switched_off(): void
    {
        $this->holding(PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionAreaView);
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"r2a2bac08c210b6a15f3a5fac0183ce54"', ...self::program(self::PROGRAM, 'Sample program')]);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 201, self::managed());

        $html = (string) $this->get('/admin/sessions/new?program='.self::PROGRAM)->getContent();
        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::PROGRAM, 'registration' => 'here', 'waitlistFollowsOrganizationSettings' => '0', 'waitlistMode' => 'inTurn'])->assertRedirect();

        $this->assertMatchesRegularExpression('#name="waitlistFollowsOrganizationSettings"[^>]*checked#', $html);
        $this->assertStringContainsString('Set on the Session settings page; switch it off to set this session\'s own. Guests are always this session\'s own.', $html);
        $this->assertSame('inTurn', $this->api->callsTo('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions')[0]['body']['waitlistMode'] ?? null, 'Switched off, the session states its own way.');
    }

    public function test_a_session_is_sent_none_of_the_prices_and_seats_typed_with_script_off_and_a_new_program_is(): void
    {
        $this->holding(PermissionKey::EventsProgramCreate, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->fallback('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 201, self::managed());
        $this->api->respond('POST', '/api/v1/programs', 201, ['etag' => '"rc719988b50cbb6871a67469bd7e95c16"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());
        $typed = ['idempotencyKey' => self::KEY, 'registration' => 'here', 'pricingLevels' => [['memberPrice' => '5', 'nonmemberPrice' => '10', 'materialsFee' => '2']], 'seats' => '8', 'guestLimit' => '1'];

        $this->post('/admin/sessions', [...self::startTyped(), ...$typed, 'programId' => self::PROGRAM])->assertRedirect();
        $this->post('/admin/sessions', [...self::startTyped(), ...$typed, 'programId' => self::PROGRAM, 'fixedProgram' => self::PROGRAM, 'fromSessionId' => self::EVENT])->assertRedirect();
        $this->post('/admin/sessions/new', [...$typed, 'programId' => 'new', 'name' => 'Open night'])->assertRedirect();

        $bodies = array_column($this->api->callsTo('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions'), 'body');
        $this->assertSame(['startsAt' => self::newStart(), 'guestLimit' => 1], $bodies[0], 'Nor how people register: it is the program\'s.');
        $this->assertSame(['startsAt' => self::newStart(), 'guestLimit' => 1, 'fromSessionId' => self::EVENT], $bodies[1]);
        $program = $this->api->callsTo('POST', '/api/v1/programs')[0]['body'];
        $this->assertIsArray($program);
        $this->assertSame(8, $program['seats'] ?? null);
        $this->assertSame([['memberPrice' => ['amount' => 500, 'currency' => 'USD'], 'nonmemberPrice' => ['amount' => 1000, 'currency' => 'USD'], 'materialsFee' => ['amount' => 200, 'currency' => 'USD']]], $program['pricingLevels'] ?? null);
    }

    public function test_a_sessions_edit_is_sent_no_program_prices_or_seats_whatever_was_posted(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $drawn = ['programId' => self::PROGRAM, 'registration' => 'here', 'note' => ''];

        $this->patch('/admin/sessions/'.self::EVENT, ['etag' => self::EVENT_TAG, ...$drawn, 'programId' => self::EVENT_PROGRAM, 'type' => 'event', 'pricingLevels' => [['memberPrice' => '5']], 'seats' => '8', 'note' => 'Bring gloves.', 'drawn' => $drawn])->assertRedirect();

        $this->assertSame([['note' => 'Bring gloves.']], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'), 'A session\'s program, prices and seats are never sent on its edit.');
    }

    public function test_a_refusal_of_the_server_comes_back_to_the_new_session_form_in_its_own_words(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();
        $words = 'Give a note of 2000 characters at most.';
        $this->api->respond('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 400, self::refused('invalidArgument', $words, ['note' => $words]));

        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::PROGRAM])->assertRedirect('http://localhost/admin/sessions/new?program='.self::PROGRAM);

        $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk()->assertSee($words);
    }

    public function test_new_event_asks_the_date_and_time_with_its_hints_and_how_it_repeats_under_them(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();

        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk();

        $page->assertSeeInOrder([
            '<legend class="form-label visually-hidden">Date and time</legend>',
            '>Starts</label>', '>Ends</label>',
            'Left empty, it ends after the program&#039;s length, 2 hours.',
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
