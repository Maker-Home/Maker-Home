<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;

/**
 * The forms of the keys and clients screens in a modal (public/assets/modal.js, <x-modal-page>): making a
 * key and registering a client from their lists, and changing either from its own page. Each form's page
 * holds one modal body; a refusal goes back to the form's own page, never to the page under the modal; a
 * change made closes the modal; and making a key or registering a client, which asks a reauthentication each
 * time, closes the modal for the one dialog that confirms it is you, whose answer draws the key or the
 * secret on a whole page, never a modal's, and keeps it nowhere. The lists are filtered by links, stack
 * on a phone, and say what to do when they are empty.
 */
final class KeysAndClientsModalTest extends AdminScreenTestCase
{
    /** A key's value as the API makes one. */
    private const string SECRET = 'mhk_pubdoor_s3cretValueShownOnceAndNeverAgain';

    /** A client's secret as the API makes one. */
    private const string CLIENT_SECRET = 'clientSecretShownThisOnceAndNeverAgainInAModal';

    /** The header the script sends. */
    private const array FROM_MODAL = [AnswerModal::HEADER => '1'];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/clients', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/permissions', 200, A::list(array_map(static fn (PermissionKey $permission): array => A::personPermission($permission->value), PermissionKey::cases())));
    }

    /**
     * The element of a page the script takes into the modal.
     *
     * @param  TestResponse<Response>  $page  The page.
     */
    private static function bodyOf(TestResponse $page): string
    {
        $html = (string) $page->getContent();
        self::assertSame(1, substr_count($html, 'data-mh-modal-body'), 'The page holds one modal body.');
        self::assertSame(1, preg_match('#<section class="mh-modal-page[^"]*" data-mh-modal-body.*?</section>#s', $html, $found));

        return $found[0] ?? '';
    }

    public function test_the_new_key_form_is_a_modals_page_with_one_save_and_cancel_back_to_the_list(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $page = $this->get('/admin/keys/new', self::FROM_MODAL);

        self::assertAdminPage($page);
        $body = self::bodyOf($page);
        $this->assertStringContainsString('data-mh-modal-title="New API key"', $body);
        $this->assertStringContainsString('action="http://localhost/admin/keys" data-mh-shown-once data-testid="keyForm">', $body);
        $this->assertStringContainsString('<a class="btn btn-link" href="http://localhost/admin/keys" data-mh-modal-close>Cancel</a>', $body);
        $this->assertSame(1, substr_count($body, 'type="submit"'), 'One Save.');
        $this->assertStringContainsString('>Create the key</button>', $body);
        $this->assertStringContainsString('value="system.role.view"', $body);
        $this->assertStringNotContainsString('type="password"', $body);
    }

    public function test_the_list_opens_new_key_in_a_modal(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([A::integrationKey('door', 'Door reader')]));

        $page = $this->get('/admin/keys');

        self::assertAdminPage($page);
        $page->assertSee('<a class="btn btn-primary" href="http://localhost/admin/keys/new" data-mh-modal data-mh-page data-testid="newKey">New key</a>', false);
    }

    public function test_a_key_refused_from_the_modal_goes_back_to_its_own_form_drawn_with_the_refusal_and_what_was_typed(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('POST', '/api/v1/integrationKeys', 422, A::refusal('endDateNeeded', 'A key that reads personal data carries an end date.', ['expiresAt' => 'Give the key an end.']));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $this->from('/admin/keys')->post('/admin/keys', ['name' => 'Export', 'permissions' => ['members.person.identify', 'members.personList.view'], 'expiresAt' => '', 'heartbeatIntervalSeconds' => ''], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/keys/new');
        $again = $this->get('/admin/keys/new', self::FROM_MODAL);

        $body = self::bodyOf($again);
        $this->assertMatchesRegularExpression('#<div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1">\s*<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="endDateNeeded">#', $body);
        $this->assertStringContainsString('Give the key an end.', $body);
        $this->assertStringContainsString('value="Export"', $body);
        $this->assertMatchesRegularExpression('#name="permissions\[\]" value="members\.personList\.view"[^>]*\schecked#', $body);
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="keyExpiresAt"#', $body);
    }

    public function test_a_number_that_is_not_one_goes_back_to_the_form_from_the_modal_before_the_api_is_asked(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);

        $this->from('/admin/keys')->post('/admin/keys', ['name' => 'Door', 'heartbeatIntervalSeconds' => 'often'], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/keys/new')->assertSessionHas(AdminFeedback::REFUSAL);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/integrationKeys'));
    }

    public function test_making_a_key_from_the_modal_closes_it_for_the_reauthentication_and_shows_the_key_once_on_a_whole_page(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('POST', '/api/v1/integrationKeys', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);
        $this->api->answer('POST', '/api/v1/integrationKeys', 201, ['integrationKey' => A::integrationKey('door', 'Door reader'), 'key' => self::SECRET, 'serverAddress' => 'https://server.example', 'qrCode' => '<svg></svg>', 'etag' => '"r65f4000cdc1a7d3975f3b5a1e5bf92bc"']);
        $input = ['name' => 'Door reader', 'permissions' => ['system.role.view'], 'expiresAt' => '', 'heartbeatIntervalSeconds' => '300'];

        $asked = $this->from('/admin/keys')->post('/admin/keys', $input, self::FROM_MODAL);

        $asked->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, '/admin/keys')->assertHeaderMissing('Location');
        $this->assertNull(session(AdminFeedback::REFUSAL), 'A reauthentication asked keeps no refusal, so the modal closes.');
        $dialog = app(Reauthentications::class)->dialogFor('/admin/keys');
        $this->assertNotNull($dialog, 'The one dialog is kept for the list under the modal.');
        $made = $this->from('/admin/keys')->post('/admin/keys', [Reauthentications::STATE_FIELD => $dialog->state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        self::assertAdminPage($made, 201);
        $made->assertSee('value="'.self::SECRET.'"', false)->assertSee('data-testid="shownOnce"', false);
        $made->assertDontSee('data-mh-modal-body', false);
        $sent = $this->api->callsTo('POST', '/api/v1/integrationKeys');
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0]['body'], $sent[1]['body'], 'The dialog\'s answer sends the form the modal held.');
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
        $this->assertStringNotContainsString(self::SECRET, serialize($log->entries()));
    }

    public function test_changing_a_key_from_the_modal_closes_it_and_the_key_says_so(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $keyId = A::id('door');
        $this->api->answer('PATCH', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Front door'));

        $saved = $this->from('/admin/keys/'.$keyId)->patch('/admin/keys/'.$keyId, ['name' => 'Front door', 'heartbeatIntervalSeconds' => '600', 'etag' => self::SAMPLE_TAG], self::FROM_MODAL);

        $saved->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/keys/'.$keyId);
        $this->assertSame('The key was changed.', session(AdminFeedback::DONE));
        $this->assertSame(['name' => 'Front door', 'heartbeatIntervalSeconds' => 600], $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId)[0]['body']);
    }

    public function test_a_change_of_a_key_refused_from_the_modal_goes_back_to_its_form_and_not_to_the_key(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $keyId = A::id('door');
        $this->api->answer('PATCH', '/api/v1/integrationKeys/'.$keyId, 400, A::refusal('malformed', 'The key could not be changed as sent.', ['name' => 'Give the key a name.']));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Door reader'));

        $this->from('/admin/keys/'.$keyId)->patch('/admin/keys/'.$keyId, ['name' => '', 'heartbeatIntervalSeconds' => '', 'etag' => self::SAMPLE_TAG], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/keys/'.$keyId.'/edit');
        $body = self::bodyOf($this->get('/admin/keys/'.$keyId.'/edit', self::FROM_MODAL));

        $this->assertStringContainsString('data-mh-modal-refusal', $body);
        $this->assertStringContainsString('Give the key a name.', $body);
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="keyName" name="name" value=""#', $body, 'What was typed is put back, not the key\'s old name.');
    }

    public function test_a_key_and_a_client_are_changed_with_the_tag_their_forms_were_drawn_with_and_a_change_made_since_is_drawn_in_the_modal_with_the_record_as_it_stands(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace', 'system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $keyId = A::id('door');
        $clientId = A::id('app');
        $newer = '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"';
        $changed = 'Someone changed this since you opened it. Open it again and make your change there.';
        $this->api->answer('GET', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Front door'));
        $this->api->answer('PATCH', '/api/v1/integrationKeys/'.$keyId, 412, A::refusal('changedSinceRead', $changed));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.$keyId, 200, [...A::integrationKey('door', 'Renamed since'), 'etag' => $newer]);
        $this->api->answer('GET', '/api/v1/clients/'.$clientId, 200, A::client('app', 'Sample app'));
        $this->api->answer('PATCH', '/api/v1/clients/'.$clientId, 412, A::refusal('changedSinceRead', $changed));
        $this->api->answer('GET', '/api/v1/clients/'.$clientId, 200, [...A::client('app', 'Renamed app'), 'etag' => $newer]);

        $keyForm = self::bodyOf($this->get('/admin/keys/'.$keyId.'/edit', self::FROM_MODAL));
        $this->from('/admin/keys/'.$keyId)->patch('/admin/keys/'.$keyId, ['name' => 'My name', 'heartbeatIntervalSeconds' => '', 'etag' => self::SAMPLE_TAG], self::FROM_MODAL)
            ->assertRedirect('http://localhost/admin/keys/'.$keyId.'/edit');
        $keyAgain = self::bodyOf($this->get('/admin/keys/'.$keyId.'/edit', self::FROM_MODAL));
        $clientForm = self::bodyOf($this->get('/admin/clients/'.$clientId.'/edit', self::FROM_MODAL));
        $this->from('/admin/clients/'.$clientId)->patch('/admin/clients/'.$clientId, ['name' => 'My app', 'returnAddresses' => 'https://app.example.org/back', 'etag' => self::SAMPLE_TAG], self::FROM_MODAL)
            ->assertRedirect('http://localhost/admin/clients/'.$clientId.'/edit');
        $clientAgain = self::bodyOf($this->get('/admin/clients/'.$clientId.'/edit', self::FROM_MODAL));

        $hidden = '<input type="hidden" name="etag" value="'.e(self::SAMPLE_TAG).'">';
        $this->assertStringContainsString($hidden, $keyForm);
        $this->assertStringContainsString($hidden, $clientForm);
        $this->assertSame(self::SAMPLE_TAG, $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId)[0]['headers']['If-Match'] ?? null);
        $this->assertSame(self::SAMPLE_TAG, $this->api->callsTo('PATCH', '/api/v1/clients/'.$clientId)[0]['headers']['If-Match'] ?? null);
        foreach ([$keyAgain, $clientAgain] as $again) {
            $this->assertStringContainsString($changed, $again);
            $this->assertStringContainsString($hidden, $again, 'The form keeps the tag it was sent with until the record is opened again.');
        }
        $this->assertStringContainsString('value="My name"', $keyAgain, 'What was typed is put back.');
        $this->assertStringContainsString('Renamed app', $clientAgain, 'The form is drawn from the record as it now stands.');
    }

    public function test_registering_a_client_from_the_modal_closes_it_for_the_reauthentication_and_shows_the_secret_once_on_a_whole_page(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->answer('POST', '/api/v1/clients', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);
        $this->api->answer('POST', '/api/v1/clients', 201, ['client' => A::client('app', 'Sample app'), 'secret' => self::CLIENT_SECRET]);

        $asked = $this->from('/admin/clients')->post('/admin/clients', ['name' => 'Sample app', 'returnAddresses' => 'https://app.example.org/signedIn'], self::FROM_MODAL);

        $asked->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, '/admin/clients');
        $dialog = app(Reauthentications::class)->dialogFor('/admin/clients');
        $this->assertNotNull($dialog);
        $registered = $this->from('/admin/clients')->post('/admin/clients', [Reauthentications::STATE_FIELD => $dialog->state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        self::assertAdminPage($registered, 201);
        $registered->assertSee('value="'.self::CLIENT_SECRET.'"', false)->assertDontSee('data-mh-modal-body', false);
        $this->assertStringNotContainsString(self::CLIENT_SECRET, serialize($this->app['session.store']->all()));
    }

    public function test_a_client_refused_from_the_modal_goes_back_to_its_own_form_with_the_address_marked(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->answer('POST', '/api/v1/clients', 400, A::refusal('malformed', 'The client could not be registered.', ['returnAddresses.0' => 'This is not an https address.']));

        $this->from('/admin/clients')->post('/admin/clients', ['name' => 'Sample app', 'returnAddresses' => 'http://app.example.org/signedIn'], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/clients/new');
        $body = self::bodyOf($this->get('/admin/clients/new', self::FROM_MODAL));

        $this->assertStringContainsString('This is not an https address.', $body);
        $this->assertMatchesRegularExpression('#class="form-control font-monospace is-invalid" id="clientAddresses"#', $body);
        $this->assertStringContainsString('>http://app.example.org/signedIn</textarea>', $body);
        $this->assertStringContainsString('<a class="btn btn-link" href="http://localhost/admin/clients" data-mh-modal-close>Cancel</a>', $body);
    }

    public function test_a_change_of_a_client_refused_from_the_modal_goes_back_to_its_form(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $clientId = A::id('app');
        $this->api->answer('PATCH', '/api/v1/clients/'.$clientId, 400, A::refusal('malformed', 'The client could not be changed.', ['returnAddresses.0' => 'This is not an https address.']));
        $this->api->answer('GET', '/api/v1/clients/'.$clientId, 200, A::client('app', 'Sample app'));

        $this->from('/admin/clients/'.$clientId)->patch('/admin/clients/'.$clientId, ['name' => 'Sample app', 'returnAddresses' => 'http://app.example.org/back', 'etag' => self::SAMPLE_TAG], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/clients/'.$clientId.'/edit');
        $body = self::bodyOf($this->get('/admin/clients/'.$clientId.'/edit', self::FROM_MODAL));

        $this->assertStringContainsString('This is not an https address.', $body);
        $this->assertStringContainsString('>http://app.example.org/back</textarea>', $body);
    }

    public function test_the_form_that_changes_this_sites_own_client_names_the_addresses_it_must_keep(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->answer('GET', '/api/v1/clients/'.A::id('frontendClient'), 200, A::client('frontendClient', 'Reference frontend', ['http://localhost/signIn/return']));
        $this->api->answer('GET', '/api/v1/clients/'.A::id('app'), 200, A::client('app', 'Sample app'));

        $own = $this->get('/admin/clients/'.A::id('frontendClient').'/edit');
        $other = $this->get('/admin/clients/'.A::id('app').'/edit');

        self::assertAdminPage($own);
        $own->assertSeeInOrder(['data-testid="ownClientAddresses"', 'http://localhost/signIn/return', 'name="returnAddresses"'], false);
        self::assertAdminPage($other);
        $other->assertDontSee('data-testid="ownClientAddresses"', false);
    }

    public function test_an_empty_list_says_so_and_offers_what_to_do(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace', 'system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/clients', 200, A::list([]));

        $none = $this->get('/admin/keys');
        $filtered = $this->get('/admin/keys?quiet=yes');
        $clients = $this->get('/admin/clients');

        self::assertAdminPage($none);
        $none->assertSeeInOrder(['data-testid="noKeys"', 'No key has been created yet.', 'href="http://localhost/admin/keys/new" data-mh-modal'], false)->assertDontSee('<table', false);
        self::assertAdminPage($filtered);
        $filtered->assertSeeInOrder(['data-testid="noKeys"', 'No results.', 'href="http://localhost/admin/keys"', 'Show all keys'], false);
        self::assertAdminPage($clients);
        $clients->assertSeeInOrder(['data-testid="noClients"', 'No app is registered yet.', 'href="http://localhost/admin/clients/new" data-mh-modal'], false);
    }

    public function test_the_lists_stack_on_a_phone_with_each_cell_named_by_its_column(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.client.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([A::integrationKey('door', 'Door reader')]));
        $this->api->answer('GET', '/api/v1/clients', 200, A::list([A::client('app', 'Sample app')]));

        $keys = (string) $this->get('/admin/keys')->getContent();
        $clients = (string) $this->get('/admin/clients')->getContent();

        $this->assertStringContainsString('class="table table-vcenter mh-table card-table"', $keys);
        $this->assertMatchesRegularExpression('#<td data-label="Status"><span class="badge bg-success-lt" data-testid="keyState">Active</span>\s*</td>#', $keys);
        $this->assertStringNotContainsString('pubdoor', $keys, 'The Key ID is on the key\'s own page only.');
        $this->assertStringNotContainsString('table-responsive', $keys, 'The table no longer scrolls sideways.');
        $this->assertStringContainsString('class="table table-vcenter mh-table card-table"', $clients);
        $this->assertStringContainsString('data-label="Redirect URIs"', $clients);
    }

    public function test_the_forms_that_make_a_key_and_register_an_app_are_marked_shown_once_so_the_browser_sends_them(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace', 'system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->answer('GET', '/api/v1/clients', 200, A::list([]));

        $key = self::bodyOf($this->get('/admin/keys/new', self::FROM_MODAL));
        $app = self::bodyOf($this->get('/admin/clients/new', self::FROM_MODAL));

        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/admin/keys" data-mh-shown-once data-testid="keyForm">#', $key);
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/admin/clients" data-mh-shown-once data-testid="clientForm">#', $app);
    }

    public function test_a_key_made_with_no_reauthentication_asked_is_answered_with_a_whole_page_and_never_a_modals_body(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('POST', '/api/v1/integrationKeys', 201, ['integrationKey' => A::integrationKey('door', 'Door reader'), 'key' => self::SECRET, 'serverAddress' => 'https://server.example', 'qrCode' => '<svg></svg>', 'etag' => '"r65f4000cdc1a7d3975f3b5a1e5bf92bc"']);

        $made = $this->from('/admin/keys/new')->post('/admin/keys', ['name' => 'Door reader', 'permissions' => ['system.role.view'], 'expiresAt' => '', 'heartbeatIntervalSeconds' => '']);

        self::assertAdminPage($made, 201);
        $made->assertSee('data-testid="shownOnce"', false)->assertSee('value="'.self::SECRET.'"', false);
        $made->assertDontSee('data-mh-modal-body', false);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/integrationKeys'));
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
    }

    public function test_an_app_registered_with_no_reauthentication_asked_is_answered_with_a_whole_page_and_never_a_modals_body(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->answer('POST', '/api/v1/clients', 201, ['client' => A::client('app', 'Sample app'), 'secret' => self::CLIENT_SECRET]);

        $made = $this->from('/admin/clients/new')->post('/admin/clients', ['name' => 'Sample app', 'returnAddresses' => 'https://app.example.org/signedIn']);

        self::assertAdminPage($made, 201);
        $made->assertSee('data-testid="shownOnce"', false)->assertSee(self::CLIENT_SECRET);
        $made->assertDontSee('data-mh-modal-body', false);
        $this->assertStringNotContainsString(self::CLIENT_SECRET, serialize($this->app['session.store']->all()));
    }
}
