<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\Reauthentications;
use Tests\Support\ServiceAnswers;

/**
 * The actions of a person's page beyond the record's own forms (docs/design.md ADM-2, MEM-21, SLK-2,
 * MIG-29, AUD-7, MSG-8): a sign-in address given after a photo ID is checked, through a reauthentication; a
 * chat account tied and untied by hand; the person brought up to date from the import source; the
 * ways to the record's history and to the actions on other screens; and which messages were an admin's test.
 * Each is offered only to a person the API says may use it, and each refusal is shown in the API's words.
 */
final class PersonPageTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string TRANSPORT = 'ChatChatChatChatChat01';

    public function test_an_admin_gives_a_sign_in_address_through_a_reauthentication_with_one_idempotency_key(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersSignInAddressChangeForAnother);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('POST', self::PERSON.'/signInAddressChanges', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'ProofProofProofProof01', 'action' => 'Give a sign-in address.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/ProofProofProofProof01/answers', 204);
        $this->api->answer('POST', self::PERSON.'/signInAddressChanges', 202);

        $page = $this->get(self::PAGE)->assertOk();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $page->getContent(), $found), 'The form carries an idempotency key the page drew.');
        $key = $found[1] ?? '';
        $this->from(self::PAGE)->post(self::PAGE.'/signInAddress', ['newAddress' => 'given@example.org', 'idTypeSeen' => 'Driver license', 'idempotencyKey' => $key])
            ->assertRedirect(self::PAGE);
        $asked = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertSame(['operationId' => 'changeSignInAddressForPerson', 'pathParameters' => ['personId' => self::OTHER]], $asked);
        $drawn = $this->get(self::PAGE)->assertOk()->assertSee('data-testid="confirmDialog"', false)->assertSee('Give a sign-in address.');
        $this->assertSame(1, preg_match('/name="'.Reauthentications::STATE_FIELD.'" value="([A-Za-z0-9_-]+)"/', (string) $drawn->getContent(), $state));
        $this->assertStringNotContainsString('value="given@example.org"', (string) $drawn->getContent(), 'What was typed is not put back into the page under the dialog.');
        $this->post(self::PAGE.'/signInAddress', [Reauthentications::STATE_FIELD => $state[1] ?? '', Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertSessionHas('admin.done', 'If the new email address can be used, a message was sent to it. The sign-in email changes once the person confirms it from that message.');

        $calls = $this->api->callsTo('POST', self::PERSON.'/signInAddressChanges');
        $this->assertCount(2, $calls);
        $this->assertSame(['newAddress' => 'given@example.org', 'idTypeSeen' => 'Driver license'], $calls[1]['body']);
        $this->assertSame($key, $calls[0]['headers']['Idempotency-Key']);
        $this->assertSame($key, $calls[1]['headers']['Idempotency-Key'], 'The sending after the reauthentication carries the same key.');
        $page->assertSee('data-testid="signInAddressForm"', false)->assertSee('Type of photo ID checked')->assertSee('Set up their sign-in');
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));
    }

    public function test_a_sign_in_address_the_api_refuses_after_the_reauthentication_comes_back_beside_the_form_in_its_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersSignInAddressChangeForAnother);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'old@example.org']));
        $this->api->answer('POST', self::PERSON.'/signInAddressChanges', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'ProofProofProofProof01', 'action' => 'Give a sign-in address.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/ProofProofProofProof01/answers', 204);
        $this->api->answer('POST', self::PERSON.'/signInAddressChanges', 403, self::refusal('roleHolder', 'For a person who holds a role, a system admin changes the sign-in address.'));

        $this->get(self::PAGE)->assertOk();
        $this->from(self::PAGE)->post(self::PAGE.'/signInAddress', ['newAddress' => 'new@example.org', 'idTypeSeen' => 'Passport', 'idempotencyKey' => str_repeat('ab', 16)])
            ->assertRedirect(self::PAGE);
        $state = session(Reauthentications::DIALOG_KEY.'.state');
        $this->assertIsString($state);
        $this->post(self::PAGE.'/signInAddress', [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])->assertRedirect('http://localhost'.self::PAGE);

        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee('For a person who holds a role, a system admin changes the sign-in address.')->assertSee('data-code="roleHolder"', false);
        $page->assertSee('value="new@example.org"', false)->assertSee('value="Passport"', false)->assertSee('Change the sign-in email')->assertSee('data-testid="signsInWith">old@example.org</dd>', false);
        $this->assertCount(2, $this->api->callsTo('POST', self::PERSON.'/signInAddressChanges'));
    }

    public function test_after_a_sending_whose_outcome_is_not_known_the_form_keeps_its_idempotency_key_and_otherwise_draws_a_new_one(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersSignInAddressChangeForAnother);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('POST', self::PERSON.'/signInAddressChanges', 503, self::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));
        $this->api->answer('POST', self::PERSON.'/signInAddressChanges', 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['newAddress' => 'This is not an email address.']));
        $sent = str_repeat('cd', 16);

        $this->post(self::PAGE.'/signInAddress', ['newAddress' => 'given@example.org', 'idTypeSeen' => 'Passport', 'idempotencyKey' => $sent])->assertRedirect('http://localhost'.self::PAGE);
        $again = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/signInAddress', ['newAddress' => 'not an address', 'idTypeSeen' => 'Passport', 'idempotencyKey' => $sent])->assertRedirect('http://localhost'.self::PAGE);
        $afterFault = $this->get(self::PAGE)->assertOk();

        $again->assertSee('name="idempotencyKey" value="'.$sent.'"', false)->assertSee('The system cannot answer just now.');
        $afterFault->assertDontSee('name="idempotencyKey" value="'.$sent.'"', false);
    }

    public function test_no_action_of_another_screen_is_offered_to_a_person_who_may_not_use_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['inChargeElsewhere' => true, 'contactPoints' => [self::chatPoint()]]));

        $page = $this->get(self::PAGE)->assertOk();

        foreach (['data-testid="signIn"', 'data-testid="tieChatAccount"', 'data-testid="importRefresh"', 'data-testid="history"', 'Unlink', 'Reset second factor'] as $absent) {
            $page->assertDontSee($absent, false);
        }
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/auditEntries'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/chatTransports'));
    }

    public function test_a_chat_account_is_tied_at_a_transport_that_takes_ties_and_a_taken_one_is_refused(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesChatAccountTie);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->always('GET', '/api/v1/chatTransports', 200, self::page([
            self::chatTransport(self::TRANSPORT, 'Sample chat', true),
            self::chatTransport('WindWindWindWindWind01', 'Winding down chat', false),
        ]));
        $this->api->answer('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()]]));
        $this->api->answer('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 409, self::refusal('chatAccountTaken', 'Another person already holds that chat account.'));

        $page = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/chatAccounts', ['pluginId' => self::TRANSPORT, 'account' => 'U0SAMPLE01'])->assertSessionHas('admin.done', 'The chat account was linked to the person.');
        $this->post(self::PAGE.'/chatAccounts', ['pluginId' => self::TRANSPORT, 'account' => 'U0SAMPLE02'])->assertRedirect('http://localhost'.self::PAGE);
        $this->get(self::PAGE)->assertSee('Another person already holds that chat account.')->assertSee('value="U0SAMPLE02"', false);
        $this->post(self::PAGE.'/chatAccounts', ['account' => 'U0SAMPLE03'])->assertSessionHas('admin.refusal.fields.pluginId', 'Choose the chat service.');

        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/chatTransports')[0]['query']);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plugins'), 'A holder of the tie permission need not see plugins.');
        $this->assertMatchesRegularExpression('#<option value="'.self::TRANSPORT.'"\s*>Sample chat</option>#', (string) $page->getContent());
        $page->assertDontSee('<option value="WindWindWindWindWind01"', false)->assertSee('data-testid="noTiesAt"', false)->assertSee('Cannot link accounts right now: Winding down chat.');
        $page->assertDontSee('data-testid="tieReplaces"', false);
        $this->assertSame(['account' => 'U0SAMPLE01'], $this->api->callsTo('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT)[0]['body']);
        $this->assertCount(2, $this->api->callsTo('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT), 'A form with no transport reaches no address.');
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_tied_chat_account_is_untied_behind_a_dialog_and_no_transport_is_offered_where_none_takes_ties(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesChatAccountTie);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()]]));
        $this->api->answer('GET', '/api/v1/chatTransports', 200, self::page([self::chatTransport(self::TRANSPORT, 'Sample chat', false)]));
        $this->api->answer('DELETE', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 204);
        $this->api->answer('DELETE', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 404, self::refusal('notFound', 'That was not found.'));

        $page = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/chatAccounts/'.self::TRANSPORT.'/removal')->assertSessionHas('admin.done', 'The chat account was unlinked from the person.');
        $this->post(self::PAGE.'/chatAccounts/'.self::TRANSPORT.'/removal')->assertSessionHas('admin.refusal.code', 'notFound');

        $page->assertSee('data-testid="chatAccount"', false)->assertSee('Sample chat: U0SAMPLE01')->assertSee('Linked by an admin')->assertSee('<details class="mh-confirm-action" id="untieChat-'.self::TRANSPORT.'"', false)->assertSee('Unlink U0SAMPLE01?');
        $page->assertSee('action="http://localhost'.self::PAGE.'/chatAccounts/'.self::TRANSPORT.'/removal"', false);
        $page->assertSee('data-testid="noChatTransport"', false)->assertSee('No chat service can link accounts right now.')->assertDontSee('Link the account');
        $this->assertCount(2, $this->api->callsTo('DELETE', self::PERSON.'/chatAccounts/'.self::TRANSPORT));
    }

    public function test_each_way_a_chat_account_was_tied_reads_as_its_own(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [
            [...self::chatPoint(), 'pluginId' => 'ChatChatChatChatChat01', 'address' => 'U0BYHAND', 'tiedBy' => 'hand'],
            [...self::chatPoint(), 'pluginId' => 'ChatChatChatChatChat02', 'address' => 'U0BYMATCH', 'tiedBy' => 'match'],
            [...self::chatPoint(), 'pluginId' => 'ChatChatChatChatChat03', 'address' => 'U0BYIMPORT', 'tiedBy' => 'import'],
        ]]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['U0BYHAND', 'Linked by an admin', 'U0BYMATCH', 'Matched by email address', 'U0BYIMPORT', 'Linked by the import']);
        $this->assertSame(3, substr_count((string) $page->getContent(), 'data-testid="tiedBy"'));
    }

    public function test_a_tie_the_client_does_not_know_how_was_made_says_nothing_of_how(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answerWithAValueAdded('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [[...self::chatPoint(), 'tiedBy' => 'laterWay']]]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('U0SAMPLE01')->assertDontSee('data-testid="tiedBy"', false)->assertDontSee('Matched by email address');
    }

    public function test_an_imported_person_is_brought_up_to_date_on_the_spot_and_a_run_under_way_is_refused(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonRefresh);
        $importedAt = self::at('-2 hours');
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['inChargeElsewhere' => true, 'importedAt' => $importedAt]));
        $this->api->answer('POST', self::PERSON.'/importRefreshes', 202, self::importRun());
        $this->api->answer('POST', self::PERSON.'/importRefreshes', 409, self::refusal('runInProgress', 'A run of this source is already under way.'));

        $page = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/importRefresh')->assertSessionHas('admin.done', 'This person is being imported again. Reload the page in a moment to see the result.')
            ->assertRedirect('http://localhost'.self::PAGE.'?refreshRun=RunRunRunRunRunRunRun01');
        $this->post(self::PAGE.'/importRefresh')->assertRedirect('http://localhost'.self::PAGE);

        $page->assertSee('data-testid="importRefresh"', false)->assertSee('Import this person now');
        $page->assertSee('Their details were last imported', false)->assertSee(self::shown('-2 hours'));
        $this->get(self::PAGE)->assertSee('A run of this source is already under way.')->assertSee('data-code="runInProgress"', false);
        $this->assertCount(2, $this->api->callsTo('POST', self::PERSON.'/importRefreshes'));
    }

    public function test_the_page_a_refresh_leads_to_shows_where_its_run_is_and_why_it_failed(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonRefresh);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['inChargeElsewhere' => true, 'importedAt' => self::at('-2 days')]));
        $run = self::PERSON.'/importRefreshes/RunRunRunRunRunRunRun01';
        $this->api->answer('GET', $run, 200, self::importRun(['state' => 'running', 'startedAt' => self::at('-1 minute')]));
        $this->api->answer('GET', $run, 200, self::importRun(['state' => 'failed', 'startedAt' => self::at('-1 minute'), 'finishedAt' => self::at('now'), 'failure' => 'The import source did not answer.']));
        $this->api->answer('GET', $run, 404, self::refusal('notFound', 'That was not found.'));

        $running = $this->get(self::PAGE.'?refreshRun=RunRunRunRunRunRunRun01')->assertOk();
        $failed = $this->get(self::PAGE.'?refreshRun=RunRunRunRunRunRunRun01')->assertOk();
        $gone = $this->get(self::PAGE.'?refreshRun=RunRunRunRunRunRunRun01')->assertOk();

        $running->assertSee('data-testid="refreshRun"', false)->assertSee('The import is running.');
        $failed->assertSee('class="alert alert-danger" role="status" data-testid="refreshRun"', false)->assertSee('The import failed: The import source did not answer.');
        $gone->assertSee('That was not found.')->assertDontSee('data-testid="refreshRun"', false);
        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="refreshRun"', false);
        $this->assertCount(3, $this->api->callsTo('GET', $run), 'The run is read only where the page names it.');
    }

    public function test_a_run_is_not_read_for_a_person_who_may_not_refresh_people(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['inChargeElsewhere' => true]));

        $this->get(self::PAGE.'?refreshRun=RunRunRunRunRunRunRun01')->assertOk()->assertDontSee('data-testid="refreshRun"', false);

        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/importRefreshes/RunRunRunRunRunRunRun01'));
    }

    public function test_a_refresh_is_offered_for_an_imported_membership_with_when_the_source_last_brought_it_and_not_for_a_record_no_import_keeps(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonRefresh, PermissionKey::MembersMembershipView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['memberships' => [
            self::membership('MemberMemberMember0001', ['inChargeElsewhere' => true, 'lastBroughtAt' => self::at('-3 hours')]),
            self::membership('MemberMemberMember0002', ['inChargeElsewhere' => true, 'plan' => ['id' => 'PlanPlanPlanPlanPlan02', 'name' => 'Second plan']]),
        ]]));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['memberships' => [self::membership('MemberMemberMember0001')]]));

        $imported = $this->get(self::PAGE)->assertOk()->assertSee('data-testid="importRefresh"', false);
        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="importRefresh"', false);

        $imported->assertSee('Their Sample plan membership was last imported')->assertSee(self::shown('-3 hours'));
        $imported->assertSee('Their Second plan membership is managed in the system you are importing from. It has not been imported yet.');
        $imported->assertDontSee('is not given here');
    }

    public function test_the_page_reads_no_history_and_leads_to_it_to_the_roles_and_to_the_second_factor_reset(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::SystemAuditView, PermissionKey::SystemRoleView, PermissionKey::MembersSecondFactorReset);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'signs@example.org', 'secondFactorSetUp' => true, 'roles' => []]));

        $page = $this->get(self::PAGE)->assertOk();

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/auditEntries'), 'The history is read on the audit trail\'s screen, when it is opened.');
        $page->assertSee('data-testid="history"', false)->assertDontSee('data-testid="historyEntry"', false);
        $page->assertSee('href="http://localhost/admin/audit?aboutPersonId='.self::OTHER.'"', false);
        $page->assertSee('href="http://localhost/admin/audit?actorPersonId='.self::OTHER.'"', false);
        $page->assertSee('href="http://localhost/admin/roles/people/'.self::OTHER.'"', false);
        $page->assertSee('<details class="mh-confirm-action" id="resetSecondFactor"', false)->assertSee('action="http://localhost/admin/sessions/secondFactorResets/'.self::OTHER.'"', false);
        $page->assertSee('data-testid="signsInWith">signs@example.org</dd>', false)->assertDontSee('data-testid="signInAddressForm"', false);
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_the_page_asks_only_for_what_it_draws_when_it_opens(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['householdId' => 'HouseHouseHouseHouse01', 'contactPoints' => [self::chatPoint()], 'household' => ['id' => 'HouseHouseHouseHouse01', 'payer' => ['id' => self::OTHER, 'name' => 'Sample Person'], 'people' => [['id' => self::OTHER, 'name' => 'Sample Person']], 'plan' => null], 'roles' => [], 'memberships' => [], ...self::included(['messages' => self::page([])])]));
        $this->api->answer('GET', '/api/v1/chatTransports', 200, self::page([self::chatTransport(self::TRANSPORT, 'Sample chat', true)]));
        $this->api->answer('GET', self::PERSON.'/serviceHoldings', 200, self::page([]));

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="history"', false)->assertSee('Sample chat: U0SAMPLE01');

        $asked = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls);
        $this->assertSame([
            'GET /api/v1/people/'.self::OTHER,
            'GET /api/v1/tokens/current',
            'GET /api/v1/people/'.self::OTHER.'/serviceHoldings',
            'GET /api/v1/chatTransports',
            'GET /api/v1/organization',
        ], $asked);
        $this->assertSame(['include' => 'messages,agreements'], $this->api->callsTo('GET', self::PERSON)[0]['query'], 'The people the person looks like are not asked for.');
    }

    public function test_an_admin_who_may_not_tie_a_chat_account_opens_the_page_in_three_calls_and_neither_list_is_called(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonList, PermissionKey::MessagesRecordView, PermissionKey::MembersMembershipView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['memberships' => [], ...self::included(['messages' => self::page([])])]));

        $page = $this->get(self::PAGE)->assertOk()->assertSee('No message was sent.')->assertDontSee('data-testid="duplicates"', false);

        $this->assertSame(['GET /api/v1/people/'.self::OTHER, 'GET /api/v1/tokens/current', 'GET /api/v1/organization'], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls));
        $page->assertSee('data-testid="endedMemberships"', false);
    }

    public function test_the_services_the_person_holds_are_shown_where_the_admin_may_see_them_with_give_a_service_where_they_may_give_one(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersServiceHoldingView, PermissionKey::MembersServiceHoldingAssign);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/serviceHoldings', 200, self::page([ServiceAnswers::holding('holding', 'other', 'Sample Person')]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['Services', 'Assign a service', 'Service', 'Unit', 'Status', 'Paid through', 'Next', 'Storage tote', '14, Rack B', 'Active']);
        $page->assertSee('href="http://localhost/admin/people/'.self::OTHER.'/services/new" data-mh-modal', false);
        $page->assertSee('href="http://localhost/admin/services/holdings/'.ServiceAnswers::holding('holding', 'other', 'Sample Person')['id'].'"', false);
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/serviceHoldings'));
    }

    public function test_an_admin_who_may_not_see_holdings_is_shown_no_services_and_none_are_read(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersServiceHoldingAssign);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="serviceHoldings"', false)->assertDontSee('Assign a service');
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/serviceHoldings'));
    }

    public function test_a_later_page_of_the_messages_reads_ten_messages_from_their_list(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesRecordView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::included(['messages' => self::page([])])));
        $this->api->answer('GET', self::PERSON.'/messages', 200, self::page([['id' => 'MessageMessageMessag01', 'notificationKey' => 'membership.lapsed', 'channel' => 'email', 'sentAt' => self::at('-4 days'), 'state' => 'sent', 'test' => false, 'blast' => null]]));

        $this->get(self::PAGE.'?messagesCursor=pageTwo')->assertOk()->assertSee('Membership lapsed');

        $this->assertSame(['include' => 'messages,agreements'], $this->api->callsTo('GET', self::PERSON)[0]['query']);
        $this->assertSame([['cursor' => 'pageTwo', 'limit' => '10']], array_column($this->api->callsTo('GET', self::PERSON.'/messages'), 'query'));
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/memberships'));
    }

    public function test_every_membership_ever_held_is_read_only_when_the_page_shows_the_ended_ones_or_a_later_page_of_them(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersMembershipView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['memberships' => [self::membership('MemberMemberMember0001')], ...self::included([])]));
        $this->api->answer('GET', self::PERSON.'/memberships', 200, self::page([self::membership('MemberMemberMember0002', ['endsOn' => self::on('-30 days'), 'standing' => 'ended'])], 'moreMemberships'));
        $this->api->answer('GET', self::PERSON.'/memberships', 200, self::page([self::membership('MemberMemberMember0003')]));

        $now = $this->get(self::PAGE)->assertOk();
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/memberships'), 'The memberships not ended come with the record.');
        $all = $this->get(self::PAGE.'?memberships=all')->assertOk();
        $this->get(self::PAGE.'?membershipsCursor=moreMemberships&memberships=all')->assertOk();

        $now->assertSee('href="http://localhost/admin/people/'.self::OTHER.'?memberships=all" data-testid="endedMemberships">Show memberships that have ended</a>', false);
        $all->assertDontSee('data-testid="endedMemberships"', false)->assertSee('membershipsCursor=moreMemberships', false)->assertSee('memberships=all', false);
        $this->assertSame([[], ['cursor' => 'moreMemberships']], array_column($this->api->callsTo('GET', self::PERSON.'/memberships'), 'query'));
    }

    public function test_an_include_that_waits_says_to_confirm_it_is_you_one_not_read_says_so_and_one_not_offered_draws_no_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => ['messages'], 'includeWaiting' => ['messages']]));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => ['messages'], 'includeWaiting' => []]));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => ['agreements'], 'includeWaiting' => []]));

        $waiting = $this->get(self::PAGE)->assertOk();
        $failed = $this->get(self::PAGE)->assertOk();
        $notOffered = $this->get(self::PAGE)->assertOk();

        $waiting->assertSeeInOrder(['data-testid="messages"', 'Confirm it is you to see this.'], false);
        $failed->assertSeeInOrder(['data-testid="messages"', 'This could not be read just now.'], false);
        $notOffered->assertDontSee('data-testid="messages"', false);
    }

    public function test_an_email_address_not_confirmed_says_so_and_its_link_is_sent_again_with_one_idempotency_key(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['emailConfirmed' => false]));
        $this->api->answer('POST', self::PERSON.'/emailConfirmationLinks', 503, self::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));
        $this->api->answer('POST', self::PERSON.'/emailConfirmationLinks', 202);

        $page = $this->get(self::PAGE)->assertOk();
        $this->assertSame(1, preg_match('/data-testid="emailLink">.*?name="idempotencyKey" value="([0-9a-f]{32})"/s', (string) $page->getContent(), $found));
        $key = $found[1] ?? '';
        $this->post(self::PAGE.'/emailConfirmationLinks', ['idempotencyKey' => $key])->assertRedirect('http://localhost'.self::PAGE);
        $again = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/emailConfirmationLinks', ['idempotencyKey' => $key])
            ->assertSessionHas('admin.done', 'A confirmation link is on its way, if the address can get one. An earlier link still works.');

        $page->assertSee('data-testid="emailNotConfirmed"', false)->assertSee('Send the confirmation link again');
        $this->assertStringContainsString('action="http://localhost'.self::PAGE.'/emailConfirmationLinks"', (string) $page->getContent());
        $again->assertSee('The system cannot answer just now.')->assertSee('name="idempotencyKey" value="'.$key.'"', false);
        $calls = $this->api->callsTo('POST', self::PERSON.'/emailConfirmationLinks');
        $this->assertSame([$key, $key], array_map(static fn (array $call): string => $call['headers']['Idempotency-Key'], $calls), 'The press after an unsure answer repeats the first sending.');
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_a_second_factor_reset_refused_after_its_reauthentication_is_shown_on_the_persons_page_in_the_apis_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersSecondFactorReset);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'signs@example.org', 'secondFactorSetUp' => true]));
        $reset = self::PERSON.'/secondFactorResets';
        $this->api->answer('POST', $reset, 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'ProofProofProofProof01', 'action' => 'Reset a second factor.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/ProofProofProofProof01/answers', 204);
        $this->api->answer('POST', $reset, 409, self::refusal('noSecondFactor', 'This person has no second factor to reset.'));
        $action = '/admin/sessions/secondFactorResets/'.self::OTHER;

        $this->from(self::PAGE)->post($action)->assertStatus(303);
        $state = session(Reauthentications::DIALOG_KEY.'.state');
        $this->assertIsString($state, 'The dialog was drawn.');
        $this->from(self::PAGE)->post($action, [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])->assertStatus(302);
        $page = $this->get(self::PAGE)->assertOk();

        $this->assertCount(2, $this->api->callsTo('POST', $reset));
        $page->assertSee('data-code="noSecondFactor"', false)->assertSee('This person has no second factor to reset.');
    }

    public function test_a_confirmed_email_address_offers_no_link(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['emailConfirmed' => true]));

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="emailConfirmed"', false)->assertDontSee('Send the confirmation link again');
    }

    public function test_no_link_is_offered_to_a_person_who_may_not_change_the_details(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['emailConfirmed' => false]));

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="emailNotConfirmed"', false)->assertDontSee('Send the confirmation link again');
    }

    public function test_a_message_an_admin_sent_as_a_test_is_marked_as_one_and_no_other_is(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesRecordView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::included(['messages' => self::page([
            ['id' => 'MessageMessageMessag01', 'notificationKey' => 'membership.lapsed', 'channel' => 'email', 'sentAt' => self::at('-4 days'), 'state' => 'sent', 'test' => true, 'blast' => null],
            ['id' => 'MessageMessageMessag02', 'notificationKey' => 'membership.renewed', 'channel' => 'email', 'sentAt' => self::at('-3 days'), 'state' => 'sent', 'test' => false, 'blast' => null],
        ])])));

        $page = $this->get(self::PAGE)->assertOk();

        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="testMessage"'));
        $this->assertMatchesRegularExpression('#Membership lapsed\s*<span class="badge bg-info-lt" data-testid="testMessage">An admin\'s test</span>#', (string) $page->getContent());
    }

    public function test_no_second_factor_reset_is_offered_for_a_person_who_has_none_set_up(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersSecondFactorReset);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'signs@example.org', 'secondFactorSetUp' => false]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('Not set up')->assertDontSee('Reset second factor')->assertDontSee('id="resetSecondFactor"', false)->assertDontSee('data-testid="signIn"', false);
    }

    public function test_a_tie_at_a_transport_the_person_has_an_account_at_says_which_it_replaces_and_a_refused_transport_is_kept_and_marked(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesChatAccountTie);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()]]));
        $this->api->always('GET', '/api/v1/chatTransports', 200, self::page([
            self::chatTransport('OtherChatOtherChatOt01', 'Another chat', true),
            self::chatTransport(self::TRANSPORT, 'Sample chat', true),
        ]));
        $this->api->answer('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['pluginId' => 'That transport cannot tie an account.']));

        $page = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/chatAccounts', ['pluginId' => self::TRANSPORT, 'account' => 'U0SAMPLE09'])->assertRedirect('http://localhost'.self::PAGE);
        $refused = $this->get(self::PAGE)->assertOk();

        $page->assertSee('Sample chat, replacing U0SAMPLE01')->assertSee('data-testid="tieReplaces"', false)->assertSee('On Sample chat the person is linked to U0SAMPLE01. Linking another account replaces it.');
        $page->assertDontSee('Another chat, replacing');
        $this->assertMatchesRegularExpression('#<option value="'.self::TRANSPORT.'"\s*selected#', (string) $refused->getContent());
        $refused->assertSee('class="form-select is-invalid" id="chatAccount-pluginId"', false)->assertSee('That transport cannot tie an account.');
    }

    public function test_the_cards_show_their_times_in_the_organizations_time_zone(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $person = self::person(self::OTHER);
        $this->api->answer('GET', self::PERSON, 200, $person);

        $page = $this->get(self::PAGE)->assertOk();

        $at = new \DateTimeImmutable((string) $person['createdAt']);
        $page->assertSee($at->setTimezone(new \DateTimeZone(self::ZONE))->format('j M Y, H:i T'));
        $page->assertDontSee($at->setTimezone(new \DateTimeZone('UTC'))->format('j M Y, H:i').' UTC');
    }

    /**
     * What a person's read carries beside the record for an admin who may be given every include.
     *
     * @param  array<string, mixed>  $given  Each include given, by name.
     * @return array<string, mixed>
     */
    private static function included(array $given): array
    {
        return ['included' => $given === [] ? new \stdClass : $given, 'includable' => ['messages', 'agreements'], 'includeWaiting' => []];
    }

    /**
     * A chat account tied by hand, as the API answers it among the contact points.
     *
     * @return array<string, mixed>
     */
    private static function chatPoint(): array
    {
        return ['channel' => 'chatDirectMessage', 'pluginId' => self::TRANSPORT, 'pluginName' => 'Sample chat', 'address' => 'U0SAMPLE01', 'working' => true, 'notWorkingReason' => null, 'tiedBy' => 'hand'];
    }

    /**
     * A chat transport as listChatTransports answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  bool  $takesTies  Whether it takes a new tie now.
     * @return array<string, mixed>
     */
    private static function chatTransport(string $id, string $name, bool $takesTies): array
    {
        return ['pluginId' => $id, 'name' => $name, 'state' => $takesTies ? 'inUse' : 'closing', 'takesTies' => $takesTies, 'findsAccounts' => true];
    }

    /**
     * A run that brings the person up to date, as the API answers it when taken.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function importRun(array $fields = []): array
    {
        return [
            'id' => 'RunRunRunRunRunRunRun01', 'pluginId' => 'SourceSourceSourceSo01', 'dryRun' => false, 'personId' => self::OTHER, 'state' => 'waiting',
            'startedByPersonId' => self::ME, 'startedAt' => null, 'finishedAt' => null, 'comparison' => [], 'unplacedCount' => 0, 'possibleDuplicateCount' => 0,
            'failure' => null, 'madeCount' => 0, 'changedCount' => 0, 'unchangedCount' => 0, 'refusedCount' => 0, 'settledCount' => 0,
            ...$fields,
        ];
    }
}
