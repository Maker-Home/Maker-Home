<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\FreshProofs;

/**
 * The actions of a person's page beyond the record's own forms (docs/design.md ADM-2, MEM-21, SLK-2,
 * MIG-29, AUD-7, MSG-8): a sign-in address given after a photo ID is checked, through a fresh proof; a
 * chat account tied and untied by hand; the person brought up to date from the import source; the
 * record's history and the ways to the actions on other screens; and which messages were an admin's test.
 * Each is offered only to a person the API says may use it, and each refusal is shown in the API's words.
 */
final class PersonPageTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string TRANSPORT = 'ChatChatChatChatChat01';

    public function test_a_volunteer_gives_a_sign_in_address_through_a_fresh_proof_with_one_idempotency_key(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersSignInAddressChangeForAnother);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('POST', self::PERSON.'/signInAddressChanges', 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/freshProofRequests', 201, ['id' => 'ProofProofProofProof01', 'proofAddress' => 'https://signin.mh.test/signIn/freshProof/ProofProofProofProof01', 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', self::PERSON.'/signInAddressChanges', 202);

        $page = $this->get(self::PAGE)->assertOk();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $page->getContent(), $found), 'The form carries an idempotency key the page drew.');
        $key = $found[1] ?? '';
        $this->post(self::PAGE.'/signInAddress', ['newAddress' => 'given@example.org', 'idKindSeen' => 'Driver license', 'idempotencyKey' => $key])
            ->assertRedirectContains('/freshProof/prove?state=');
        $asked = $this->api->callsTo('POST', '/api/v1/freshProofRequests')[0]['body'];
        $this->assertIsArray($asked);
        $this->assertSame(['operationId' => 'changeSignInAddressForPerson', 'pathParameters' => ['personId' => self::OTHER]], ['operationId' => $asked['operationId'], 'pathParameters' => $asked['pathParameters']]);
        $this->assertIsString($asked['state']);
        $this->get('/freshProof/return?state='.$asked['state'])->assertOk()->assertDontSee('given@example.org');
        $this->post(self::PAGE.'/signInAddress', [FreshProofs::STATE_FIELD => $asked['state']])
            ->assertSessionHas('admin.done', 'A message went to the new address if it can be used. The sign-in address changes once the person confirms it from there.');

        $calls = $this->api->callsTo('POST', self::PERSON.'/signInAddressChanges');
        $this->assertCount(2, $calls);
        $this->assertSame(['newAddress' => 'given@example.org', 'idKindSeen' => 'Driver license'], $calls[1]['body']);
        $this->assertSame($key, $calls[0]['headers']['Idempotency-Key']);
        $this->assertSame($key, $calls[1]['headers']['Idempotency-Key'], 'The sending after the proof carries the same key.');
        $page->assertSee('data-testid="signInAddressForm"', false)->assertSee('Kind of photo ID checked')->assertSee('Give the sign-in');
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));
    }

    public function test_a_sign_in_address_the_api_refuses_after_the_proof_comes_back_beside_the_form_in_its_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersSignInAddressChangeForAnother);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'old@example.org']));
        $this->api->answer('POST', self::PERSON.'/signInAddressChanges', 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/freshProofRequests', 201, ['id' => 'ProofProofProofProof01', 'proofAddress' => 'https://signin.mh.test/signIn/freshProof/ProofProofProofProof01', 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', self::PERSON.'/signInAddressChanges', 403, self::refusal('roleHolder', 'For a person who holds a role, a system admin changes the sign-in address.'));

        $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/signInAddress', ['newAddress' => 'new@example.org', 'idKindSeen' => 'Passport', 'idempotencyKey' => str_repeat('ab', 16)])
            ->assertRedirectContains('/freshProof/prove?state=');
        $asked = $this->api->callsTo('POST', '/api/v1/freshProofRequests')[0]['body'];
        $this->assertIsArray($asked);
        $this->assertIsString($asked['state']);
        $this->get('/freshProof/return?state='.$asked['state'])->assertOk();
        $this->post(self::PAGE.'/signInAddress', [FreshProofs::STATE_FIELD => $asked['state']])->assertRedirect('http://localhost'.self::PAGE);

        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee('For a person who holds a role, a system admin changes the sign-in address.')->assertSee('data-code="roleHolder"', false);
        $page->assertSee('value="new@example.org"', false)->assertSee('value="Passport"', false)->assertSee('Change the sign-in address')->assertSee('Signs in with old@example.org.');
        $this->assertCount(2, $this->api->callsTo('POST', self::PERSON.'/signInAddressChanges'));
    }

    public function test_after_a_sending_whose_outcome_is_not_known_the_form_keeps_its_idempotency_key_and_otherwise_draws_a_new_one(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersSignInAddressChangeForAnother);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('POST', self::PERSON.'/signInAddressChanges', 503, self::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));
        $this->api->answer('POST', self::PERSON.'/signInAddressChanges', 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['newAddress' => 'This is not an email address.']));
        $sent = str_repeat('cd', 16);

        $this->post(self::PAGE.'/signInAddress', ['newAddress' => 'given@example.org', 'idKindSeen' => 'Passport', 'idempotencyKey' => $sent])->assertRedirect('http://localhost'.self::PAGE);
        $again = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/signInAddress', ['newAddress' => 'not an address', 'idKindSeen' => 'Passport', 'idempotencyKey' => $sent])->assertRedirect('http://localhost'.self::PAGE);
        $afterFault = $this->get(self::PAGE)->assertOk();

        $again->assertSee('name="idempotencyKey" value="'.$sent.'"', false)->assertSee('The system cannot answer just now.');
        $afterFault->assertDontSee('name="idempotencyKey" value="'.$sent.'"', false);
    }

    public function test_no_action_of_another_screen_is_offered_to_a_person_who_may_not_use_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['inChargeElsewhere' => true, 'contactPoints' => [self::chatPoint()]]));

        $page = $this->get(self::PAGE)->assertOk();

        foreach (['data-testid="signIn"', 'data-testid="tieChatAccount"', 'data-testid="importRefresh"', 'data-testid="history"', 'Untie', 'Reset the second factor'] as $absent) {
            $page->assertDontSee($absent, false);
        }
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/auditEntries'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/providers'));
    }

    public function test_a_chat_account_is_tied_at_a_transport_that_carries_chat_and_a_taken_one_is_refused(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesChatAccountTie, PermissionKey::SystemProviderView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->always('GET', '/api/v1/providers', 200, self::page([
            self::transport(self::TRANSPORT, 'Sample chat', ['carriesChat']),
            self::transport('MailMailMailMailMail01', 'Sample mail', ['carriesEmail']),
        ]));
        $this->api->answer('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()]]));
        $this->api->answer('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 409, self::refusal('chatAccountTaken', 'Another person already holds that chat account.'));

        $page = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/chatAccounts', ['providerId' => self::TRANSPORT, 'account' => 'U0SAMPLE01'])->assertSessionHas('admin.done', 'The chat account was tied to the person.');
        $this->post(self::PAGE.'/chatAccounts', ['providerId' => self::TRANSPORT, 'account' => 'U0SAMPLE02'])->assertRedirect('http://localhost'.self::PAGE);
        $this->get(self::PAGE)->assertSee('Another person already holds that chat account.')->assertSee('value="U0SAMPLE02"', false);
        $this->post(self::PAGE.'/chatAccounts', ['account' => 'U0SAMPLE03'])->assertSessionHas('admin.refusal.fields.providerId', 'Choose the chat transport.');

        $this->assertSame(['capability' => 'messageTransport', 'state' => 'inUse'], $this->api->callsTo('GET', '/api/v1/providers')[0]['query']);
        $this->assertMatchesRegularExpression('#<option value="'.self::TRANSPORT.'"\s*>Sample chat</option>#', (string) $page->getContent());
        $page->assertDontSee('Sample mail')->assertDontSee('data-testid="tieReplaces"', false);
        $this->assertSame(['account' => 'U0SAMPLE01'], $this->api->callsTo('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT)[0]['body']);
        $this->assertCount(2, $this->api->callsTo('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT), 'A form with no transport reaches no address.');
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_tied_chat_account_is_untied_behind_a_dialog_and_no_transport_is_offered_without_seeing_providers(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesChatAccountTie);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()]]));
        $this->api->answer('DELETE', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 204);
        $this->api->answer('DELETE', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 404, self::refusal('notFound', 'That was not found.'));

        $page = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/chatAccounts/'.self::TRANSPORT.'/removal')->assertSessionHas('admin.done', 'The chat account was untied from the person.');
        $this->post(self::PAGE.'/chatAccounts/'.self::TRANSPORT.'/removal')->assertSessionHas('admin.refusal.code', 'notFound');

        $page->assertSee('data-testid="chatAccount"', false)->assertSee('Tied by hand')->assertSee('data-bs-target="#untieChat-'.self::TRANSPORT.'"', false);
        $page->assertSee('action="http://localhost'.self::PAGE.'/chatAccounts/'.self::TRANSPORT.'/removal"', false);
        $page->assertSee('data-testid="chatTiedByAdmin"', false)->assertSee('A system admin ties a chat account by hand')->assertDontSee('Tie the account');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/providers'));
        $this->assertCount(2, $this->api->callsTo('DELETE', self::PERSON.'/chatAccounts/'.self::TRANSPORT));
    }

    public function test_an_imported_person_is_brought_up_to_date_on_the_spot_and_a_run_under_way_is_refused(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonRefresh);
        $importedAt = self::at('-2 hours');
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['inChargeElsewhere' => true, 'importedAt' => $importedAt]));
        $this->api->answer('POST', self::PERSON.'/importRefreshes', 202, self::importRun());
        $this->api->answer('POST', self::PERSON.'/importRefreshes', 409, self::refusal('runInProgress', 'A run of this source is already under way.'));

        $page = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/importRefresh')->assertSessionHas('admin.done', 'The person is being brought up to date from the import source. Open their page again in a moment to see it.');
        $this->post(self::PAGE.'/importRefresh')->assertRedirect('http://localhost'.self::PAGE);

        $page->assertSee('data-testid="importRefresh"', false)->assertSee('Bring up to date now');
        $page->assertSee('Last brought from the import source', false)->assertSee(self::shown('-2 hours'));
        $this->get(self::PAGE)->assertSee('A run of this source is already under way.')->assertSee('data-code="runInProgress"', false);
        $this->assertCount(2, $this->api->callsTo('POST', self::PERSON.'/importRefreshes'));
    }

    public function test_a_refresh_is_offered_for_an_imported_membership_and_not_for_a_record_no_import_keeps(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonRefresh, PermissionKey::MembersMembershipView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/memberships', 200, self::page([self::membership('MemberMemberMember0001', ['inChargeElsewhere' => true])]));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/memberships', 200, self::page([self::membership('MemberMemberMember0001')]));

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="importRefresh"', false);
        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="importRefresh"', false);
    }

    public function test_the_page_shows_the_records_newest_changes_and_leads_to_the_trail_the_roles_and_the_second_factor_reset(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::SystemAuditView, PermissionKey::SystemRoleView, PermissionKey::MembersSecondFactorReset);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'signs@example.org', 'secondFactorSetUp' => true]));
        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::page([self::auditEntry()]));
        $this->api->answer('GET', self::PERSON.'/givenRoles', 200, self::page([]));

        $page = $this->get(self::PAGE)->assertOk();

        // The record's own changes alone: every view of the page is a read on the record's trail, and would
        // fill the card, and what the person did to other records is not this record's history.
        $this->assertSame(['recordKind' => 'person', 'recordId' => self::OTHER, 'kind' => 'change', 'limit' => '5'], $this->api->callsTo('GET', '/api/v1/auditEntries')[0]['query']);
        $page->assertSee('data-testid="historyEntry"', false)->assertSee('through updatePersonDetails')->assertSee('phone, email');
        $page->assertSee('href="http://localhost/admin/audit?recordKind=person&amp;recordId='.self::OTHER.'"', false);
        $page->assertSee('href="http://localhost/admin/audit?actorPersonId='.self::OTHER.'"', false);
        $page->assertSee('href="http://localhost/admin/roles/people/'.self::OTHER.'"', false);
        $page->assertSee('data-bs-target="#resetSecondFactor"', false)->assertSee('action="http://localhost/admin/sessions/secondFactorResets/'.self::OTHER.'"', false);
        $page->assertSee('Signs in with signs@example.org.')->assertDontSee('data-testid="signInAddressForm"', false);
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_history_the_api_refuses_is_shown_in_its_place_in_its_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::SystemAuditView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', '/api/v1/auditEntries', 403, self::refusal('secondFactorNeeded', 'Give your second factor again to read the trail.'));

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="history"', false)->assertSee('Give your second factor again to read the trail.');
    }

    public function test_a_message_an_admin_sent_as_a_test_is_marked_as_one_and_no_other_is(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesRecordView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/messages', 200, self::page([
            ['id' => 'MessageMessageMessag01', 'notificationKey' => 'membership.lapsed', 'channel' => 'email', 'sentAt' => self::at('-4 days'), 'state' => 'sent', 'test' => true],
            ['id' => 'MessageMessageMessag02', 'notificationKey' => 'membership.renewed', 'channel' => 'email', 'sentAt' => self::at('-3 days'), 'state' => 'sent', 'test' => false],
        ]));

        $page = $this->get(self::PAGE)->assertOk();

        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="testMessage"'));
        $this->assertMatchesRegularExpression('#membership\.lapsed\s*<span class="badge bg-info-lt" data-testid="testMessage">An admin\'s test</span>#', (string) $page->getContent());
    }

    public function test_no_second_factor_reset_is_offered_for_a_person_who_has_none_set_up(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersSecondFactorReset);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'signs@example.org', 'secondFactorSetUp' => false]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('Not set up')->assertDontSee('Reset the second factor')->assertDontSee('id="resetSecondFactor"', false)->assertDontSee('data-testid="signIn"', false);
    }

    public function test_a_tie_at_a_transport_the_person_has_an_account_at_says_which_it_replaces_and_a_refused_transport_is_kept_and_marked(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesChatAccountTie, PermissionKey::SystemProviderView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()]]));
        $this->api->always('GET', '/api/v1/providers', 200, self::page([
            self::transport('OtherChatOtherChatOt01', 'Another chat', ['carriesChat']),
            self::transport(self::TRANSPORT, 'Sample chat', ['carriesChat']),
        ]));
        $this->api->answer('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['providerId' => 'That transport cannot tie an account.']));

        $page = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/chatAccounts', ['providerId' => self::TRANSPORT, 'account' => 'U0SAMPLE09'])->assertRedirect('http://localhost'.self::PAGE);
        $refused = $this->get(self::PAGE)->assertOk();

        $page->assertSee('Sample chat, replacing U0SAMPLE01')->assertSee('data-testid="tieReplaces"', false)->assertSee('At Sample chat the person already has the account U0SAMPLE01.');
        $page->assertDontSee('Another chat, replacing');
        $this->assertMatchesRegularExpression('#<option value="'.self::TRANSPORT.'"\s*selected#', (string) $refused->getContent());
        $refused->assertSee('class="form-select is-invalid" id="chatAccount-providerId"', false)->assertSee('That transport cannot tie an account.');
    }

    public function test_the_cards_show_their_times_in_the_organizations_time_zone(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::SystemAuditView);
        $person = self::person(self::OTHER);
        $this->api->answer('GET', self::PERSON, 200, $person);
        $entry = self::auditEntry();
        $this->api->answer('GET', '/api/v1/auditEntries', 200, self::page([$entry]));

        $page = $this->get(self::PAGE)->assertOk();

        $at = new \DateTimeImmutable((string) $entry['at']);
        $page->assertSee($at->setTimezone(new \DateTimeZone(self::ZONE))->format('j M Y, H:i T'));
        $page->assertSee((new \DateTimeImmutable((string) $person['createdAt']))->setTimezone(new \DateTimeZone(self::ZONE))->format('j M Y, H:i T'));
        $page->assertDontSee($at->setTimezone(new \DateTimeZone('UTC'))->format('j M Y, H:i').' UTC');
    }

    /**
     * A chat account tied by hand, as the API answers it among the contact points.
     *
     * @return array<string, mixed>
     */
    private static function chatPoint(): array
    {
        return ['channel' => 'chatDirectMessage', 'providerId' => self::TRANSPORT, 'address' => 'U0SAMPLE01', 'working' => true, 'notWorkingReason' => null, 'tiedBy' => 'hand'];
    }

    /**
     * A message transport as the API answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  list<string>  $abilities  What it declares it can do.
     * @return array<string, mixed>
     */
    private static function transport(string $id, string $name, array $abilities): array
    {
        return [
            'id' => $id, 'name' => $name, 'capability' => 'messageTransport', 'interfaceVersion' => '1', 'state' => 'inUse',
            'fits' => true, 'unfitReason' => null, 'abilities' => $abilities, 'settings' => [], 'leastAuthority' => null, 'incomingWebhookAddress' => null, 'listensTo' => [], 'recentFaultCount' => 0,
        ];
    }

    /**
     * A run that brings the person up to date, as the API answers it when taken.
     *
     * @return array<string, mixed>
     */
    private static function importRun(): array
    {
        return [
            'id' => 'RunRunRunRunRunRunRun01', 'providerId' => 'SourceSourceSourceSo01', 'dryRun' => false, 'personId' => self::OTHER, 'state' => 'waiting',
            'startedByPersonId' => self::ME, 'startedAt' => null, 'finishedAt' => null, 'comparison' => [], 'unplacedCount' => 0, 'possibleDuplicateCount' => 0,
            'failure' => null, 'madeCount' => 0, 'changedCount' => 0, 'unchangedCount' => 0, 'refusedCount' => 0, 'settledCount' => 0,
        ];
    }

    /**
     * An entry of the person's record's audit trail, as the API answers it.
     *
     * @return array<string, mixed>
     */
    private static function auditEntry(): array
    {
        return [
            'id' => 'EntryEntryEntryEntry01',
            'at' => self::at('-2 hours'),
            'kind' => 'change',
            'actor' => ['kind' => 'person', 'personId' => self::ME, 'integrationKeyId' => null, 'forPersonId' => null, 'cause' => null],
            'credential' => ['kind' => 'token', 'scope' => 'everything'],
            'operationId' => 'updatePersonDetails',
            'record' => ['kind' => 'person', 'id' => self::OTHER],
            'changes' => [
                ['field' => 'phone', 'auditClass' => 'ordinary', 'before' => null, 'after' => '+15555550100'],
                ['field' => 'email', 'auditClass' => 'sensitive', 'before' => null, 'after' => null],
            ],
            'from' => ['statedAddress' => null, 'connectionAddress' => null, 'vouchedBy' => 'none', 'vouchingIntegrationKeyId' => null],
            'requestId' => null,
        ];
    }
}
