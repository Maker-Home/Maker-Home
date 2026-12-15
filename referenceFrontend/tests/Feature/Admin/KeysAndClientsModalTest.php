<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\Reauthentications;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The keys and clients screens around their pages: registering a client in a modal (public/assets/modal.js,
 * <x-modal-page>), whose page holds one modal body, whose refusal goes back to the form's own page, never to the
 * page under the modal, and which, asking a reauthentication each time, closes the modal for the one dialog that
 * confirms it is you, whose answer draws the secret on a whole page, never a modal's, and keeps it nowhere; a
 * new key's answer drawn as a whole page too; a key's and an app's page sent with the tag it was drawn with;
 * and the lists, which stack on a phone and say what to do when they are empty.
 */
final class KeysAndClientsModalTest extends AdminScreenTestCase
{
    /** A key's value as the API makes one. */
    private const string SECRET = 'mhk_pubdoor_s3cretValueShownOnceAndNeverAgain';

    /** A client's secret as the API makes one. */
    private const string CLIENT_SECRET = 'clientSecretShownThisOnceAndNeverAgainInAModal';

    /** The header the script sends. */
    private const array FROM_MODAL = [RespondToModal::HEADER => '1'];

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

    public function test_a_key_and_a_client_are_changed_with_the_tag_their_pages_were_drawn_with_and_a_change_made_since_comes_back_with_what_was_typed(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace', 'system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $keyId = A::id('door');
        $clientId = A::id('app');
        $newer = '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"';
        $changed = 'Someone changed this since you opened it. Open it again and make your change there.';
        $this->api->respond('GET', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Front door'));
        $this->api->respond('GET', '/api/v1/integrationKeys/'.$keyId, 200, [...A::integrationKey('door', 'Renamed since'), 'etag' => $newer]);
        $this->api->respond('PATCH', '/api/v1/integrationKeys/'.$keyId, 412, A::refusal('changedSinceRead', $changed));
        $this->api->respond('GET', '/api/v1/clients/'.$clientId, 200, A::client('app', 'Sample app'));
        $this->api->respond('GET', '/api/v1/clients/'.$clientId, 200, [...A::client('app', 'Renamed app'), 'etag' => $newer]);
        $this->api->respond('PATCH', '/api/v1/clients/'.$clientId, 412, A::refusal('changedSinceRead', $changed));

        $keyPage = (string) $this->get('/admin/keys/'.$keyId)->getContent();
        $this->from('/admin/keys/'.$keyId)->patch('/admin/keys/'.$keyId, ['name' => 'My name', 'heartbeatIntervalSeconds' => '', 'etag' => self::SAMPLE_TAG])
            ->assertRedirect('/admin/keys/'.$keyId);
        $keyAgain = (string) $this->get('/admin/keys/'.$keyId)->getContent();
        $clientPage = (string) $this->get('/admin/clients/'.$clientId)->getContent();
        $this->from('/admin/clients/'.$clientId)->patch('/admin/clients/'.$clientId, ['name' => 'My app', 'redirectUris' => 'https://app.example.org/back', 'etag' => self::SAMPLE_TAG])
            ->assertRedirect('/admin/clients/'.$clientId);
        $clientAgain = (string) $this->get('/admin/clients/'.$clientId)->getContent();

        $hidden = '<input type="hidden" name="etag" value="'.e(self::SAMPLE_TAG).'">';
        $this->assertStringContainsString($hidden, $keyPage);
        $this->assertStringContainsString($hidden, $clientPage);
        $this->assertSame(self::SAMPLE_TAG, $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId)[0]['headers']['If-Match'] ?? null);
        $this->assertSame(self::SAMPLE_TAG, $this->api->callsTo('PATCH', '/api/v1/clients/'.$clientId)[0]['headers']['If-Match'] ?? null);
        foreach ([$keyAgain, $clientAgain] as $again) {
            $this->assertStringContainsString($changed, $again);
            $this->assertStringContainsString($hidden, $again, 'The form keeps the tag it was sent with until the record is opened again.');
        }
        $this->assertStringContainsString('value="My name"', $keyAgain, 'What was typed is put back.');
        $this->assertStringContainsString('value="My app"', $clientAgain, 'What was typed is put back.');
    }

    public function test_registering_a_client_from_the_modal_closes_it_for_the_reauthentication_and_shows_the_secret_once_on_a_whole_page(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->respond('POST', '/api/v1/clients', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);
        $this->api->respond('POST', '/api/v1/clients', 201, ['client' => A::client('app', 'Sample app'), 'secret' => self::CLIENT_SECRET]);

        $asked = $this->from('/admin/clients')->post('/admin/clients', ['name' => 'Sample app', 'redirectUris' => 'https://app.example.org/signedIn'], self::FROM_MODAL);

        $asked->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, '/admin/clients');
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
        $this->api->respond('POST', '/api/v1/clients', 400, A::refusal('invalidArgument', 'The client could not be registered.', ['redirectUris.0' => 'This is not an https address.']));

        $this->from('/admin/clients')->post('/admin/clients', ['name' => 'Sample app', 'redirectUris' => 'http://app.example.org/signedIn'], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/clients/new');
        $body = self::bodyOf($this->get('/admin/clients/new', self::FROM_MODAL));

        $this->assertStringContainsString('This is not an https address.', $body);
        $this->assertMatchesRegularExpression('#class="form-control font-monospace is-invalid" id="clientAddresses"#', $body);
        $this->assertStringContainsString('>http://app.example.org/signedIn</textarea>', $body);
        $this->assertStringContainsString('<a class="btn btn-link" href="http://localhost/admin/clients" data-mh-modal-close>Cancel</a>', $body);
    }

    public function test_an_empty_list_says_so_and_offers_what_to_do(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace', 'system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->respond('GET', '/api/v1/integrationKeys', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/integrationKeys', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/clients', 200, A::list([]));

        $none = $this->get('/admin/keys');
        $filtered = $this->get('/admin/keys?quiet=yes');
        $clients = $this->get('/admin/clients');

        self::assertAdminPage($none);
        $none->assertSeeInOrder(['data-testid="noKeys"', 'No key has been created yet.', 'href="http://localhost/admin/keys/new" data-testid="newKeyFromEmpty"'], false)->assertDontSee('<table class="table', false);
        self::assertAdminPage($filtered);
        $filtered->assertSeeInOrder(['data-testid="noKeys"', 'No results.', 'href="http://localhost/admin/keys"', 'Show all keys'], false);
        self::assertAdminPage($clients);
        $clients->assertSeeInOrder(['data-testid="noClients"', 'No app is registered yet.', 'href="http://localhost/admin/clients/new" data-mh-modal'], false);
    }

    public function test_the_lists_stack_on_a_phone_with_each_cell_named_by_its_column(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.client.view']);
        $this->api->respond('GET', '/api/v1/integrationKeys', 200, A::list([A::integrationKey('door', 'Door reader')]));
        $this->api->respond('GET', '/api/v1/clients', 200, A::list([A::client('app', 'Sample app')]));

        $keys = (string) $this->get('/admin/keys')->getContent();
        $clients = (string) $this->get('/admin/clients')->getContent();

        $this->assertStringContainsString('class="table table-vcenter mh-table card-table"', $keys);
        $this->assertMatchesRegularExpression('#<td data-label="Status"><span class="badge bg-success-lt" data-testid="keyState">Active</span>\s*</td>#', $keys);
        $this->assertStringNotContainsString('pubdoor', $keys, 'The Key ID is on the key\'s own page only.');
        $this->assertStringNotContainsString('table-responsive', $keys, 'The table no longer scrolls sideways.');
        $this->assertStringContainsString('class="table table-vcenter mh-table card-table"', $clients);
        $this->assertStringContainsString('data-label="Redirect URIs"', $clients);
    }

    public function test_the_form_that_registers_an_app_is_marked_shown_once_so_the_browser_sends_it(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace', 'system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->respond('GET', '/api/v1/clients', 200, A::list([]));

        $app = self::bodyOf($this->get('/admin/clients/new', self::FROM_MODAL));

        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/admin/clients" data-mh-shown-once data-testid="clientForm">#', $app);
    }

    public function test_a_key_made_with_no_reauthentication_asked_is_answered_with_a_whole_page_and_never_a_modals_body(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->respond('POST', '/api/v1/integrationKeys', 201, ['integrationKey' => A::integrationKey('door', 'Door reader'), 'key' => self::SECRET, 'serverUrl' => 'https://server.example', 'serverCertificateFingerprint' => null, 'send' => null, 'qrCode' => '<svg></svg>', 'etag' => '"r65f4000cdc1a7d3975f3b5a1e5bf92bc"']);

        $made = $this->from('/admin/keys/new')->post('/admin/keys/new', ['name' => 'Door reader', 'permissions' => ['system.role.view'], 'expiresAt' => '', 'heartbeatIntervalSeconds' => '']);

        self::assertAdminPage($made, 201);
        $made->assertSee('data-testid="shownOnce"', false)->assertSee('value="'.self::SECRET.'"', false);
        $made->assertDontSee('data-mh-modal-body', false);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/integrationKeys'));
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
    }

    public function test_an_app_registered_with_no_reauthentication_asked_is_answered_with_a_whole_page_and_never_a_modals_body(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->respond('POST', '/api/v1/clients', 201, ['client' => A::client('app', 'Sample app'), 'secret' => self::CLIENT_SECRET]);

        $made = $this->from('/admin/clients/new')->post('/admin/clients', ['name' => 'Sample app', 'redirectUris' => 'https://app.example.org/signedIn']);

        self::assertAdminPage($made, 201);
        $made->assertSee('data-testid="shownOnce"', false)->assertSee(self::CLIENT_SECRET);
        $made->assertDontSee('data-mh-modal-body', false);
        $this->assertStringNotContainsString(self::CLIENT_SECRET, serialize($this->app['session.store']->all()));
    }
}
