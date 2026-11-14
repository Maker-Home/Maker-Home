<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Providers;

use App\ApiClient\PermissionKey;
use App\Services\Admin\FreshProofs;
use Tests\Feature\Admin\IntegrationScreenTestCase;

/**
 * The providers screens (docs/design.md ADM-4, INT-2, INT-4, INT-6, INT-11, INT-15): the list with its
 * filters and pages, one provider with its manifest, settings and faults, each form sent as the
 * operation takes it, a secret never drawn back, the fresh proof's round trip, each refusal in the API's
 * words, and nothing offered to a person without the permission.
 */
final class ProvidersScreenTest extends IntegrationScreenTestCase
{
    private const string PROVIDER_ID = 'ProviderId000000000001';

    /** The provider's fields as its page draws them, for a form sent from that page. */
    private const array DRAWN = ['senderAddress' => 'sender@example.org', 'batchSize' => '10', 'sandbox' => '1'];

    private const string PROVIDER_PATH = '/api/v1/providers/'.self::PROVIDER_ID;

    public function test_the_list_shows_each_provider_with_its_capability_state_and_faults_and_pages_on(): void
    {
        $this->holding(PermissionKey::SystemProviderView);
        $this->api->answer('GET', '/api/v1/providers', 200, ['items' => [self::provider(), self::provider(['id' => 'ProviderId000000000002', 'name' => 'Second sample', 'state' => 'closing', 'recentFaultCount' => 3])], 'nextCursor' => 'nextPageCursor']);

        $response = $this->get('/admin/providers?capability=messageTransport&state=inUse');

        $response->assertOk();
        self::assertAnAdminPage($response);
        self::assertMenuOffers($response, 'Providers', true);
        $response->assertSeeInOrder(['Sample mail', 'Messages', 'In use', '1.2', 'Second sample', 'Closing', '3']);
        $response->assertSee('href="http://localhost/admin/providers/'.self::PROVIDER_ID.'"', false);
        $response->assertSee('href="http://localhost/admin/providers?capability=messageTransport&amp;state=inUse&amp;cursor=nextPageCursor"', false);
        $this->assertSame(['capability' => 'messageTransport', 'state' => 'inUse'], $this->onlyCallTo('GET', '/api/v1/providers')['query']);
    }

    public function test_the_next_page_sends_the_apis_cursor(): void
    {
        $this->holding(PermissionKey::SystemProviderView);
        $this->api->answer('GET', '/api/v1/providers', 200, ['items' => [self::provider()], 'nextCursor' => null]);

        $response = $this->get('/admin/providers?cursor=nextPageCursor');

        $response->assertOk()->assertSee('<span class="page-link">Next page</span>', false);
        $this->assertSame(['cursor' => 'nextPageCursor'], $this->onlyCallTo('GET', '/api/v1/providers')['query']);
    }

    public function test_a_person_without_the_permission_is_not_offered_the_screen_and_is_shown_the_apis_refusal(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/providers', 403, self::refusal('permissionMissing', 'You may not see the providers.'));

        $response = $this->get('/admin/providers');

        $response->assertForbidden()->assertSee('You may not see the providers.')->assertSee('data-testid="refusal"', false);
        self::assertMenuOffers($response, 'Providers', false);
        self::assertAnAdminPage($response);
    }

    public function test_one_provider_shows_its_manifest_its_settings_without_a_secret_and_its_faults(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderChangeKeys, PermissionKey::SystemProviderManage);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider());
        $this->api->answer('GET', self::PROVIDER_PATH.'/faults', 200, ['items' => [[
            'id' => 'FaultId000000000000001', 'at' => self::at('-1 day'), 'kind' => 'timedOut', 'summary' => 'The outside system did not answer in time.', 'requestId' => 'request-1',
        ]], 'nextCursor' => 'faultsCursor']);

        $response = $this->get('/admin/providers/'.self::PROVIDER_ID);

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSee('A key that can only send mail.');
        $response->assertSee('https://server.mh.test/api/v1/providers/'.self::PROVIDER_ID.'/incomingWebhooks');
        $response->assertSee('message.bounced');
        $response->assertSee('name="settings[senderAddress]" value="sender@example.org"', false);
        $response->assertSee('name="settings[apiKey]" value=""', false);
        $response->assertSee('A secret, set. It is never shown again');
        $response->assertSeeInOrder([self::shown('-1 day'), 'Timed out', 'The outside system did not answer in time.', 'request-1']);
        $response->assertSee('href="http://localhost/admin/providers/'.self::PROVIDER_ID.'?cursor=faultsCursor"', false);
        $response->assertSee('data-testid="stateForm"', false)->assertSee('data-testid="testForm"', false);
    }

    public function test_a_provider_that_does_not_fit_says_so_with_the_apis_reason_on_its_page_and_in_the_list(): void
    {
        $this->holding(PermissionKey::SystemProviderView);
        $unfit = self::provider(['fits' => false, 'unfitReason' => 'Its folder has changed since it was accepted: accept the update.']);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, $unfit);
        $this->api->answer('GET', self::PROVIDER_PATH.'/faults', 200, ['items' => [], 'nextCursor' => null]);
        $this->api->answer('GET', '/api/v1/providers', 200, ['items' => [$unfit, self::provider(['id' => 'ProviderId000000000002', 'name' => 'Second sample'])], 'nextCursor' => null]);

        $page = $this->get('/admin/providers/'.self::PROVIDER_ID);
        $list = $this->get('/admin/providers');

        $page->assertOk()->assertSee('data-testid="providerUnfit"', false)->assertSee('Does not fit');
        $page->assertSeeInOrder(['data-testid="unfitReason"', 'It is handed to nothing, whatever its state says.', 'Its folder has changed since it was accepted: accept the update.'], false);
        $list->assertOk();
        $this->assertSame(1, substr_count((string) $list->getContent(), 'data-testid="providerUnfit"'), 'Only the provider that does not fit is marked.');
        $list->assertSee('title="Its folder has changed since it was accepted: accept the update."', false);
    }

    public function test_a_provider_that_fits_is_not_marked(): void
    {
        $this->holding(PermissionKey::SystemProviderView);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider());
        $this->api->answer('GET', self::PROVIDER_PATH.'/faults', 200, ['items' => [], 'nextCursor' => null]);

        $response = $this->get('/admin/providers/'.self::PROVIDER_ID);

        $response->assertOk()->assertDontSee('data-testid="providerUnfit"', false)->assertDontSee('data-testid="unfitReason"', false);
    }

    public function test_a_person_who_may_only_look_sees_no_form(): void
    {
        $this->holding(PermissionKey::SystemProviderView);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider());
        $this->api->answer('GET', self::PROVIDER_PATH.'/faults', 200, ['items' => [], 'nextCursor' => null]);

        $response = $this->get('/admin/providers/'.self::PROVIDER_ID);

        $response->assertOk()->assertSee('data-testid="settingsList"', false)->assertSee('a secret, set');
        $response->assertDontSee('data-testid="settingsForm"', false)->assertDontSee('data-testid="stateForm"', false)->assertDontSee('data-testid="testForm"', false);
    }

    public function test_a_provider_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::SystemProviderView);
        $this->api->answer('GET', self::PROVIDER_PATH, 404, self::refusal('notFound', 'There is no such provider.'));

        $this->get('/admin/providers/'.self::PROVIDER_ID)->assertNotFound()->assertSee('There is no such provider.');
    }

    public function test_saving_sends_only_what_changed_and_a_secret_only_when_typed(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderChangeKeys);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider());
        $this->api->answer('PUT', self::PROVIDER_PATH.'/settings', 200, self::provider());

        $response = $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', ['settings' => ['senderAddress' => 'sender@example.org', 'apiKey' => 'a new secret', 'batchSize' => '25', 'sandbox' => '0'], 'drawn' => self::DRAWN]);

        $response->assertRedirect('http://localhost/admin/providers/'.self::PROVIDER_ID)->assertSessionMissing('_old_input');
        $this->assertSame(['settings' => ['apiKey' => 'a new secret', 'batchSize' => 25, 'sandbox' => false]], $this->onlyCallTo('PUT', self::PROVIDER_PATH.'/settings')['body']);
    }

    public function test_a_setting_with_no_value_yet_is_drawn_and_sent_in_its_type_with_its_description(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderChangeKeys);
        $unset = self::provider(['settings' => [
            ['key' => 'accountId', 'type' => 'integer', 'description' => 'The number of the account at the outside system.', 'secret' => false, 'isSet' => false, 'value' => null],
            ['key' => 'sandbox', 'type' => 'boolean', 'description' => 'Whether calls go to the test sandbox.', 'secret' => false, 'isSet' => false, 'value' => null],
        ]]);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, $unset);
        $this->api->answer('GET', self::PROVIDER_PATH.'/faults', 200, ['items' => [], 'nextCursor' => null]);
        $this->api->answer('PUT', self::PROVIDER_PATH.'/settings', 200, $unset);

        $page = $this->get('/admin/providers/'.self::PROVIDER_ID);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, $unset);
        $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', ['settings' => ['accountId' => '271828', 'sandbox' => '1'], 'drawn' => ['accountId' => '', 'sandbox' => '']]);

        $page->assertOk()->assertSee('The number of the account at the outside system.')->assertSee('Whether calls go to the test sandbox.');
        $page->assertSee('<input type="number"  step="1"  class="form-control" id="setting0"', false)->assertSee('<input type="hidden" name="drawn[sandbox]" value="">', false);
        $this->assertSame(['settings' => ['accountId' => 271828, 'sandbox' => true]], $this->onlyCallTo('PUT', self::PROVIDER_PATH.'/settings')['body']);
    }

    public function test_each_field_is_drawn_by_its_declared_type_with_its_description_and_a_secret_stays_out_of_the_password_store(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderChangeKeys);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider(['settings' => self::unsetSettings()]));
        $this->api->answer('GET', self::PROVIDER_PATH.'/faults', 200, ['items' => [], 'nextCursor' => null]);

        $response = $this->get('/admin/providers/'.self::PROVIDER_ID)->assertOk();

        $page = (string) $response->getContent();
        $this->assertMatchesRegularExpression('#<input type="number"\s+step="1"\s+class="form-control" id="setting0" name="settings\[accountId\]" value=""#', $page);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="drawn\[sandbox\]" value="">\s*<label class="form-label" for="setting1">sandbox</label>\s*<select class="form-select" id="setting1" name="settings\[sandbox\]"[^>]*>\s*<option value=""\s+selected>Not set</option>\s*<option value="1"\s*>Yes</option>\s*<option value="0"\s*>No</option>#', $page);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="drawn\[accountId\]" value="">#', $page);
        $this->assertDoesNotMatchRegularExpression('#name="drawn\[apiKey\]"#', $page, 'A secret is never drawn.');
        $this->assertMatchesRegularExpression('#<input type="number"\s+step="any"\s+class="form-control" id="setting2" name="settings\[rate\]"#', $page);
        $response->assertSee('type="url"', false)->assertSee('The account at the source.')->assertSee('Whether calls go to the sandbox.');
        $response->assertSee('name="settings[apiKey]" value="" autocomplete="new-password"', false)->assertSee('name="clear[apiKey]" value="1"', false);
        $response->assertSee('<code data-testid="providerId">'.self::PROVIDER_ID.'</code>', false);
        self::assertAnAdminPage($response);
    }

    public function test_an_integer_and_a_boolean_with_no_value_yet_are_given_their_first_as_their_declared_types(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderChangeKeys);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider(['settings' => self::unsetSettings()]));
        $this->api->answer('PUT', self::PROVIDER_PATH.'/settings', 200, self::provider());

        $drawn = ['accountId' => '', 'sandbox' => '', 'rate' => '', 'callAddress' => ''];
        $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', ['settings' => ['accountId' => '12345', 'sandbox' => '1', 'rate' => '2.5', 'callAddress' => 'https://source.example.org/', 'apiKey' => ''], 'drawn' => $drawn]);
        $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', ['settings' => ['accountId' => '', 'sandbox' => '', 'rate' => '', 'callAddress' => '', 'apiKey' => ''], 'drawn' => $drawn]);

        $sent = $this->api->callsTo('PUT', self::PROVIDER_PATH.'/settings');
        $this->assertCount(1, $sent, 'A form left as it is sends nothing, and a yes or no left not set stays unset.');
        $this->assertSame(['settings' => ['accountId' => 12345, 'sandbox' => true, 'rate' => 2.5, 'callAddress' => 'https://source.example.org/']], $sent[0]['body']);
    }

    public function test_a_value_changed_by_someone_else_since_the_page_was_drawn_is_not_put_back(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderChangeKeys);
        $changedMeanwhile = self::provider(['settings' => [
            ['key' => 'senderAddress', 'type' => 'text', 'description' => 'The address mail is sent from.', 'secret' => false, 'isSet' => true, 'value' => 'another@example.org'],
            ['key' => 'apiKey', 'type' => 'text', 'description' => 'The key the provider gave.', 'secret' => true, 'isSet' => true, 'value' => null],
            ['key' => 'batchSize', 'type' => 'integer', 'description' => 'How many messages go in one call.', 'secret' => false, 'isSet' => true, 'value' => 10],
            ['key' => 'sandbox', 'type' => 'boolean', 'description' => 'Whether mail goes to the provider\'s test sandbox.', 'secret' => false, 'isSet' => true, 'value' => false],
        ]]);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, $changedMeanwhile);
        $this->api->answer('PUT', self::PROVIDER_PATH.'/settings', 200, $changedMeanwhile);

        $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', ['settings' => ['senderAddress' => 'sender@example.org', 'apiKey' => '', 'batchSize' => '20', 'sandbox' => '1'], 'drawn' => self::DRAWN]);

        $this->assertSame(['settings' => ['batchSize' => 20]], $this->onlyCallTo('PUT', self::PROVIDER_PATH.'/settings')['body']);
    }

    public function test_a_yes_or_no_never_set_can_be_given_no_and_one_set_can_be_put_back_to_not_set(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderChangeKeys);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider(['settings' => self::unsetSettings()]));
        $this->api->answer('PUT', self::PROVIDER_PATH.'/settings', 200, self::provider());
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider());
        $this->api->answer('PUT', self::PROVIDER_PATH.'/settings', 200, self::provider());

        $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', ['settings' => ['sandbox' => '0'], 'drawn' => ['sandbox' => '']]);
        $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', ['settings' => ['sandbox' => ''], 'drawn' => ['sandbox' => '1']]);

        $sent = array_map(static fn (array $call): mixed => $call['body'], $this->api->callsTo('PUT', self::PROVIDER_PATH.'/settings'));
        $this->assertSame([['settings' => ['sandbox' => false]], ['settings' => ['sandbox' => null]]], $sent);
    }

    public function test_a_secret_is_sent_as_its_declared_type_and_a_whole_number_too_long_to_hold_as_typed(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderChangeKeys);
        $settings = [
            ['key' => 'pin', 'type' => 'integer', 'description' => 'The account\'s number, kept secret.', 'secret' => true, 'isSet' => false, 'value' => null],
            ['key' => 'batchSize', 'type' => 'integer', 'description' => 'How many messages go in one call.', 'secret' => false, 'isSet' => true, 'value' => 10],
        ];
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider(['settings' => $settings]));
        $this->api->answer('PUT', self::PROVIDER_PATH.'/settings', 200, self::provider(['settings' => $settings]));
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider(['settings' => $settings]));
        $this->api->answer('PUT', self::PROVIDER_PATH.'/settings', 400, self::refusal('malformed', 'Some settings need another look.', ['settings.batchSize' => 'This must be a whole number.']));

        $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', ['settings' => ['pin' => '4711', 'batchSize' => '10'], 'drawn' => ['batchSize' => '10']]);
        $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', ['settings' => ['pin' => '', 'batchSize' => '12345678901234567890'], 'drawn' => ['batchSize' => '10']]);

        $sent = $this->api->callsTo('PUT', self::PROVIDER_PATH.'/settings');
        $this->assertSame(['settings' => ['pin' => 4711]], $sent[0]['body']);
        $this->assertSame(['settings' => ['batchSize' => '12345678901234567890']], $sent[1]['body']);
    }

    public function test_a_secret_is_cleared_only_by_its_tick_and_an_emptied_field_leaves_it_as_it_is(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderChangeKeys);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider());
        $this->api->answer('PUT', self::PROVIDER_PATH.'/settings', 200, self::provider());

        $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', ['settings' => ['apiKey' => ''], 'clear' => ['apiKey' => '1']]);

        $this->assertSame(['settings' => ['apiKey' => null]], $this->onlyCallTo('PUT', self::PROVIDER_PATH.'/settings')['body']);
    }

    public function test_an_empty_secret_is_left_as_it_is_and_nothing_changed_sends_nothing(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderChangeKeys);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider());

        $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', ['settings' => ['senderAddress' => 'sender@example.org', 'apiKey' => '', 'batchSize' => '10', 'sandbox' => '1'], 'drawn' => self::DRAWN])
            ->assertRedirect('http://localhost/admin/providers/'.self::PROVIDER_ID)
            ->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->assertSame([], $this->api->callsTo('PUT', self::PROVIDER_PATH.'/settings'));
    }

    public function test_a_refused_setting_is_marked_on_its_field_and_the_secret_is_not_kept(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderChangeKeys);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider());
        $this->api->answer('PUT', self::PROVIDER_PATH.'/settings', 400, self::refusal('malformed', 'Some settings need another look.', ['settings.senderAddress' => 'This is not an email address.']));

        $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', ['settings' => ['senderAddress' => 'not an address', 'apiKey' => 'typed secret'], 'drawn' => self::DRAWN])
            ->assertRedirect('http://localhost/admin/providers/'.self::PROVIDER_ID)
            ->assertSessionHas('_old_input', ['settings' => ['senderAddress' => 'not an address']]);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider());
        $this->api->answer('GET', self::PROVIDER_PATH.'/faults', 200, ['items' => [], 'nextCursor' => null]);

        $page = $this->get('/admin/providers/'.self::PROVIDER_ID);

        $page->assertSee('Some settings need another look.')->assertSee('This is not an email address.');
        $page->assertSee('class="form-control is-invalid" id="setting0" name="settings[senderAddress]" value="not an address"', false);
        $page->assertDontSee('typed secret');
    }

    public function test_saving_that_asks_for_a_fresh_proof_goes_to_give_it_and_finishes_with_the_kept_settings_once(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderChangeKeys);
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider());
        $this->api->answer('PUT', self::PROVIDER_PATH.'/settings', 403, self::freshProofNeeded());
        $this->proofAddressAnswered();

        $asked = $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', ['settings' => ['apiKey' => 'a new secret']]);

        $asked->assertRedirectContains('/freshProof/prove?state=');
        $state = $this->askedState();
        $this->assertSame([
            'operationId' => 'changeProviderSettings',
            'pathParameters' => ['providerId' => self::PROVIDER_ID],
            'returnAddress' => 'http://localhost/freshProof/return',
            'state' => $state,
        ], $this->onlyCallTo('POST', '/api/v1/freshProofRequests')['body']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{32}$/', $state);

        $this->get('/freshProof/return?state='.$state)->assertOk()->assertDontSee('a new secret');
        $this->api->answer('GET', self::PROVIDER_PATH, 200, self::provider());
        $this->api->answer('PUT', self::PROVIDER_PATH.'/settings', 200, self::provider());

        $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', [FreshProofs::STATE_FIELD => $state])
            ->assertRedirect('http://localhost/admin/providers/'.self::PROVIDER_ID)
            ->assertSessionHas('admin.done', 'The settings were saved.');
        $sent = $this->api->callsTo('PUT', self::PROVIDER_PATH.'/settings');
        $this->assertCount(2, $sent);
        $this->assertSame(['settings' => ['apiKey' => 'a new secret']], $sent[1]['body']);

        $this->put('/admin/providers/'.self::PROVIDER_ID.'/settings', [FreshProofs::STATE_FIELD => $state])
            ->assertStatus(409);
        $this->assertCount(2, $this->api->callsTo('PUT', self::PROVIDER_PATH.'/settings'));
    }

    public function test_a_return_this_browser_did_not_ask_for_is_not_found(): void
    {
        $this->holding();

        $this->get('/freshProof/return?state='.str_repeat('ab', 16))->assertNotFound();
    }

    public function test_changing_the_state_asks_for_a_proof_and_finishes_with_the_kept_state(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderManage);
        $this->api->answer('PUT', self::PROVIDER_PATH.'/state', 403, self::freshProofNeeded());
        $this->proofAddressAnswered();

        $this->put('/admin/providers/'.self::PROVIDER_ID.'/state', ['state' => 'closing'])
            ->assertRedirectContains('/freshProof/prove?state=');
        $this->api->answer('PUT', self::PROVIDER_PATH.'/state', 200, self::provider(['state' => 'closing']));

        $this->sendAgainAfterTheProof('PUT', '/admin/providers/'.self::PROVIDER_ID.'/state')
            ->assertSessionHas('admin.done', 'The provider is now closing.');
        $this->assertSame(['state' => 'closing'], $this->api->callsTo('PUT', self::PROVIDER_PATH.'/state')[1]['body']);
    }

    public function test_a_state_the_api_refuses_is_shown_in_its_words(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderManage);
        $this->api->answer('PUT', self::PROVIDER_PATH.'/state', 409, self::refusal('stillDependedOn', 'Something still depends on this provider.'));

        $this->put('/admin/providers/'.self::PROVIDER_ID.'/state', ['state' => 'off'])
            ->assertRedirect('http://localhost/admin/providers/'.self::PROVIDER_ID)
            ->assertSessionHas('admin.refusal', ['code' => 'stillDependedOn', 'message' => 'Something still depends on this provider.', 'fields' => []]);
    }

    public function test_the_self_test_sends_the_pages_idempotency_key_and_says_what_it_found(): void
    {
        $this->holding(PermissionKey::SystemProviderView, PermissionKey::SystemProviderManage);
        $this->api->answer('POST', self::PROVIDER_PATH.'/tests', 200, ['passed' => false, 'detail' => 'The outside system refused the key.']);

        $this->post('/admin/providers/'.self::PROVIDER_ID.'/tests', ['idempotencyKey' => 'pageDrawnKey'])
            ->assertSessionHas('admin.refusal', ['code' => 'testNotPassed', 'message' => 'The test did not pass. The outside system refused the key.', 'fields' => []]);
        $this->assertSame('pageDrawnKey', $this->onlyCallTo('POST', self::PROVIDER_PATH.'/tests')['headers']['Idempotency-Key'] ?? null);

        $this->api->answer('POST', self::PROVIDER_PATH.'/tests', 200, ['passed' => true, 'detail' => 'The key can send.']);
        $this->post('/admin/providers/'.self::PROVIDER_ID.'/tests', ['idempotencyKey' => 'anotherKey'])
            ->assertSessionHas('admin.done', 'The test passed. The key can send.');
    }

    /**
     * Settings as a provider whose manifest declares one of each type answers them, none yet given a
     * value but the secret.
     *
     * @return list<array<string, mixed>>
     */
    private static function unsetSettings(): array
    {
        return [
            ['key' => 'accountId', 'type' => 'integer', 'description' => 'The account at the source.', 'secret' => false, 'isSet' => false, 'value' => null],
            ['key' => 'sandbox', 'type' => 'boolean', 'description' => 'Whether calls go to the sandbox.', 'secret' => false, 'isSet' => false, 'value' => null],
            ['key' => 'rate', 'type' => 'number', 'description' => 'Calls a second.', 'secret' => false, 'isSet' => false, 'value' => null],
            ['key' => 'callAddress', 'type' => 'address', 'description' => 'Where the source is called.', 'secret' => false, 'isSet' => false, 'value' => null],
            ['key' => 'apiKey', 'type' => 'text', 'description' => 'The key the source gave.', 'secret' => true, 'isSet' => true, 'value' => null],
        ];
    }

    /**
     * A provider as readProvider answers it.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @return array<string, mixed>
     */
    private static function provider(array $overrides = []): array
    {
        return [...[
            'id' => self::PROVIDER_ID,
            'name' => 'Sample mail',
            'capability' => 'messageTransport',
            'interfaceVersion' => '1.2',
            'state' => 'inUse',
            'fits' => true,
            'unfitReason' => null,
            'abilities' => ['bounceReports'],
            'settings' => [
                ['key' => 'senderAddress', 'type' => 'text', 'description' => 'The address mail is sent from.', 'secret' => false, 'isSet' => true, 'value' => 'sender@example.org'],
                ['key' => 'apiKey', 'type' => 'text', 'description' => 'The key the provider gave.', 'secret' => true, 'isSet' => true, 'value' => null],
                ['key' => 'batchSize', 'type' => 'integer', 'description' => 'How many messages go in one call.', 'secret' => false, 'isSet' => true, 'value' => 10],
                ['key' => 'sandbox', 'type' => 'boolean', 'description' => 'Whether mail goes to the provider\'s test sandbox.', 'secret' => false, 'isSet' => true, 'value' => true],
            ],
            'leastAuthority' => 'A key that can only send mail.',
            'incomingWebhookAddress' => 'https://server.mh.test/api/v1/providers/'.self::PROVIDER_ID.'/incomingWebhooks',
            'listensTo' => ['message.bounced'],
            'recentFaultCount' => 1,
        ], ...$overrides];
    }
}
