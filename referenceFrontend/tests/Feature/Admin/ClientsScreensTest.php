<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Clients\ShowClient;
use App\Services\Admin\AdminFeedback;
use App\Support\FrontendWiring;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The admin screens for clients (docs/design.md API-14, API-17, D185): the list, registering a client
 * with its secret shown once and kept nowhere, an app's page that is its form, changing and removing one
 * through a reauthentication, the
 * API's refusals in its words, the words that say an app acts as each person who signs in through it,
 * and the screens not offered to a person who may not view clients.
 */
final class ClientsScreensTest extends AdminScreenTestCase
{
    /** A client's secret as the API makes one. */
    private const string SECRET = 'clientSecretShownThisOnceAndNeverAgain';

    public function test_the_clients_are_listed_with_their_return_addresses(): void
    {
        $this->signInHolding(['system.client.view']);
        $this->api->respond('GET', '/api/v1/clients', 200, A::list([A::client('app', 'Sample app', ['https://app.example.org/signedIn', 'https://app.example.org/reauthenticated'])]));

        $page = $this->get('/admin/clients');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Apps');
        $page->assertSeeInOrder(['Sample app', 'https://app.example.org/signedIn', 'https://app.example.org/reauthenticated']);
    }

    public function test_the_list_and_the_form_to_register_an_app_say_that_an_app_acts_as_the_person(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->respond('GET', '/api/v1/clients', 200, A::list([A::client('app', 'Sample app')]));
        $this->api->respond('GET', '/api/v1/clients/'.A::id('app'), 200, A::client('app', 'Sample app'));

        $list = $this->get('/admin/clients');
        $new = $this->get('/admin/clients/new');
        $page = $this->get('/admin/clients/'.A::id('app'));

        $list->assertOk()->assertSee('Frontends of this system. An app registered here acts as each person who signs in through it.', false)->assertDontSee('Sites and apps people sign in to');
        $new->assertOk()->assertSeeInOrder([
            'data-testid="appActsAsPerson"',
            '<h2 class="alert-title h4">An app acts as the person</h2>',
            "Everyone who signs in through this app gives it everything they may do here, an admin's role included. Register only a frontend of this system. Signing in to another service, such as a wiki, is not available.",
            'name="name"',
        ], false);
        $page->assertOk()->assertSee('name="name"', false)->assertDontSee('appActsAsPerson', false);
    }

    public function test_a_person_who_may_not_view_clients_is_not_offered_them_and_is_shown_the_refusal(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/clients', 403, A::refusal('permissionMissing', 'You may not see the clients.'));

        $page = $this->get('/admin/clients');

        self::assertAdminPage($page, 403);
        self::assertMenuDisables($page, 'Apps');
        $page->assertSee('You may not see the clients.');
    }

    public function test_registering_a_client_asks_for_a_reauthentication_and_shows_its_secret_once_and_keeps_it_nowhere(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->get('/admin/clients/new')->assertOk()->assertSee('name="returnAddresses"', false);
        $input = ['name' => 'Sample app', 'returnAddresses' => "https://app.example.org/signedIn\r\n\r\nhttps://app.example.org/reauthenticated\r\n"];

        $response = $this->sendThroughReauthentication('POST', '/api/v1/clients', 201, ['client' => A::client('app', 'Sample app'), 'secret' => self::SECRET], '/admin/clients/new', 'POST', '/admin/clients', $input, 'registerClient', []);

        self::assertAdminPage($response, 201);
        $response->assertSee('value="'.self::SECRET.'"', false)->assertSee('value="'.A::id('app').'"', false);
        $this->assertSame(['name' => 'Sample app', 'returnAddresses' => ['https://app.example.org/signedIn', 'https://app.example.org/reauthenticated']], $this->api->callsTo('POST', '/api/v1/clients')[1]['body']);
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
        $this->api->respond('GET', '/api/v1/clients/'.A::id('app'), 200, A::client('app', 'Sample app'));
        $this->get('/admin/clients/'.A::id('app'))->assertOk()->assertDontSee(self::SECRET);
    }

    public function test_an_address_the_api_refuses_comes_back_marked_on_the_form(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->respond('POST', '/api/v1/clients', 400, A::refusal('invalidArgument', 'The client could not be registered.', ['returnAddresses.0' => 'This is not an https address.']));

        $response = $this->from('/admin/clients/new')->post('/admin/clients', ['name' => 'Sample app', 'returnAddresses' => 'http://app.example.org/signedIn']);

        $this->assertBackWithRefusal($response, '/admin/clients/new', 'This is not an https address.', 'clientAddresses');
    }

    public function test_an_apps_page_is_its_form_with_its_addresses_and_leads_with_removing_it(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->respond('GET', '/api/v1/clients/'.A::id('app'), 200, A::client('app', 'Sample app', ['https://app.example.org/a', 'https://app.example.org/b']));

        $page = $this->get('/admin/clients/'.A::id('app'));

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['data-mh-record-form="'.ShowClient::FORM_ID.'"', 'Delete', 'data-testid="clientForm"', 'name="_method" value="PATCH"', 'id="clientAddresses"', "https://app.example.org/a\nhttps://app.example.org/b", 'Client ID'], false);
        $page->assertDontSee('data-mh-modal-body', false)->assertDontSee('data-testid="changeClient"', false);
    }

    public function test_a_person_who_may_only_view_clients_is_drawn_registering_changing_and_removing_disabled(): void
    {
        $this->signInHolding(['system.client.view']);
        $this->api->respond('GET', '/api/v1/clients/'.A::id('app'), 200, A::client('app', 'Sample app'));
        $this->api->respond('GET', '/api/v1/clients', 200, A::list([A::client('app', 'Sample app')]));

        $page = $this->get('/admin/clients/'.A::id('app'));
        $list = $this->get('/admin/clients');

        self::assertAdminPage($page);
        $page->assertSee('Sample app')->assertDontSee(' id="removeClient"', false);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="save">Save/', (string) $page->getContent());
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")?[^>]*data-testid="removeClient"/', (string) $page->getContent());
        $this->assertMatchesRegularExpression('#<fieldset\s+disabled data-testid="clientFields">#', (string) $page->getContent());
        self::assertAdminPage($list);
        $list->assertSee('Sample app')->assertDontSee('href="http://localhost/admin/clients/new"', false);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="newClient">Register an app/', (string) $list->getContent());
    }

    public function test_the_pages_of_the_apps_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/clients', [PermissionKey::SystemClientView], function (): void {
            $this->api->respond('GET', '/api/v1/clients', 200, A::list([]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/clients/'.A::id('app'), [PermissionKey::SystemClientView], function (): void {
            $this->api->respond('GET', '/api/v1/clients/'.A::id('app'), 200, A::client('app', 'Sample app'));
        }, ['discard', 'discardItem']);
    }

    public function test_a_client_the_api_does_not_find_is_not_found(): void
    {
        $this->signInHolding(['system.client.view']);
        $this->api->respond('GET', '/api/v1/clients/'.A::id('other'), 404, A::refusal('notFound', 'There is no such client.'));

        self::assertAdminPage($this->get('/admin/clients/'.A::id('other'))->assertSee('There is no such client.'), 404);
    }

    public function test_changing_a_client_asks_for_a_reauthentication_for_that_client(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $clientId = A::id('app');

        $response = $this->sendThroughReauthentication('PATCH', '/api/v1/clients/'.$clientId, 200, A::client('app', 'Renamed app'), '/admin/clients/'.$clientId, 'PATCH', '/admin/clients/'.$clientId, ['name' => 'Renamed app', 'returnAddresses' => 'https://app.example.org/signedIn', 'etag' => self::SAMPLE_TAG], 'changeClient', ['clientId' => $clientId]);

        $response->assertRedirect('/admin/clients/'.$clientId)->assertSessionHas(AdminFeedback::DONE, 'App saved');
        $this->assertSame(['name' => 'Renamed app', 'returnAddresses' => ['https://app.example.org/signedIn']], $this->api->callsTo('PATCH', '/api/v1/clients/'.$clientId)[1]['body']);
    }

    public function test_removing_a_client_asks_for_a_reauthentication_and_goes_on_to_the_clients(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $clientId = A::id('app');

        $response = $this->sendThroughReauthentication('DELETE', '/api/v1/clients/'.$clientId, 204, null, '/admin/clients/'.$clientId, 'DELETE', '/admin/clients/'.$clientId, ['etag' => self::SAMPLE_TAG], 'removeClient', ['clientId' => $clientId]);

        $response->assertRedirect('/admin/clients')->assertSessionMissing(AdminFeedback::DONE);
    }

    public function test_a_reauthentication_the_api_will_not_ask_for_is_shown_in_its_words(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $clientId = A::id('app');
        $this->api->respond('DELETE', '/api/v1/clients/'.$clientId, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 422, A::refusal('noReauthenticationAsked', 'This action does not ask you to prove it is you.'));
        $this->api->respond('GET', '/api/v1/clients/'.$clientId, 200, A::client('app', 'Sample app'));

        $this->assertBackWithRefusal($this->from('/admin/clients/'.$clientId)->delete('/admin/clients/'.$clientId, ['etag' => self::SAMPLE_TAG]), '/admin/clients/'.$clientId, 'This action does not ask you to prove it is you.');
    }

    public function test_this_sites_own_client_says_so_on_the_page_and_in_the_remove_dialog(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->respond('GET', '/api/v1/clients/'.A::id('frontendClient'), 200, A::client('frontendClient', 'Reference frontend', ['http://localhost/signIn/return', 'http://localhost/reauthentication/return']));

        $page = $this->get('/admin/clients/'.A::id('frontendClient'));

        self::assertAdminPage($page);
        $page->assertSee('data-testid="ownClient"', false)->assertSee('data-testid="ownClientWarning"', false);
        $page->assertDontSee('mh client')->assertSee('registers the site again on the server')->assertSeeInOrder(['data-testid="ownClientAddresses">Keep these redirect URIs, or nobody can sign in here, you included:', '<li><code>http://localhost/signIn/return</code></li>'], false);
        $page->assertSee("Removing it revokes this site's key, so every page here stops, for you and everyone else.", false);
        $page->assertDontSee('stops everyone signing in here');
        $page->assertDontSee('<li><code>http://localhost/reauthentication/return</code></li>', false);
    }

    public function test_this_sites_own_return_addresses_are_one_for_each_of_its_own_addresses_and_never_the_requests_host(): void
    {
        /** @var array<string, mixed> $configuration */
        $configuration = config('frontend');
        $this->app->instance(FrontendWiring::class, FrontendWiring::fromConfiguration([...$configuration, 'frontend_addresses' => 'https://members.example.org,https://door.example.org:8443']));
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->respond('GET', '/api/v1/clients/'.A::id('frontendClient'), 200, A::client('frontendClient', 'Reference frontend', ['https://members.example.org/signIn/return']));

        $page = $this->get('/admin/clients/'.A::id('frontendClient'));

        $page->assertSee('<li><code>https://members.example.org/signIn/return</code></li>', false);
        $page->assertSee('<li><code>https://door.example.org:8443/signIn/return</code></li>', false);
        $page->assertDontSee('<li><code>http://localhost/signIn/return</code></li>', false);
    }

    public function test_another_client_carries_no_warning_of_this_sites_own(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->respond('GET', '/api/v1/clients/'.A::id('app'), 200, A::client('app', 'Sample app'));

        $page = $this->get('/admin/clients/'.A::id('app'));

        self::assertAdminPage($page);
        $page->assertDontSee('data-testid="ownClient"', false)->assertDontSee('data-testid="ownClientWarning"', false);
    }

    public function test_the_client_form_takes_a_name_as_long_as_the_contract_allows(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);

        $this->get('/admin/clients/new')->assertOk()->assertSee('maxlength="100"', false)->assertDontSee('maxlength="80"', false);
    }
}
