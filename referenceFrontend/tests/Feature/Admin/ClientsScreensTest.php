<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\AdminAnswers;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The admin screens for clients (docs/design.md API-14, API-17, D185): the list, registering a client
 * with its secret shown once and kept nowhere, changing and removing one through a fresh proof, the
 * API's refusals in its words, and the screens not offered to a person who may not view clients.
 */
final class ClientsScreensTest extends AdminScreenTestCase
{
    /** A client's secret as the API makes one. */
    private const string SECRET = 'clientSecretShownThisOnceAndNeverAgain';

    public function test_the_clients_are_listed_with_their_return_addresses(): void
    {
        $this->signInHolding(['system.client.view']);
        $this->api->answer('GET', '/api/v1/clients', 200, A::list([A::client('app', 'Sample app', ['https://app.example.org/signedIn', 'https://app.example.org/proofGiven'])]));

        $page = $this->get('/admin/clients');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Clients');
        $page->assertSeeInOrder(['Sample app', 'https://app.example.org/signedIn', 'https://app.example.org/proofGiven']);
    }

    public function test_a_person_who_may_not_view_clients_is_not_offered_them_and_is_shown_the_refusal(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/clients', 403, A::refusal('permissionMissing', 'You may not see the clients.'));

        $page = $this->get('/admin/clients');

        self::assertAdminPage($page, 403);
        self::assertMenuLacks($page, 'Clients');
        $page->assertSee('You may not see the clients.');
    }

    public function test_registering_a_client_asks_for_a_proof_and_shows_its_secret_once_and_keeps_it_nowhere(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.manage']);
        $this->get('/admin/clients/new')->assertOk()->assertSee('name="returnAddresses"', false);
        $input = ['name' => 'Sample app', 'returnAddresses' => "https://app.example.org/signedIn\r\n\r\nhttps://app.example.org/proofGiven\r\n"];

        $answer = $this->sendThroughFreshProof('POST', '/api/v1/clients', 201, ['client' => A::client('app', 'Sample app'), 'secret' => self::SECRET], '/admin/clients/new', 'POST', '/admin/clients', $input, 'registerClient', []);

        self::assertAdminPage($answer, 201);
        $answer->assertSee('value="'.self::SECRET.'"', false)->assertSee('value="'.A::id('app').'"', false);
        $this->assertSame(['name' => 'Sample app', 'returnAddresses' => ['https://app.example.org/signedIn', 'https://app.example.org/proofGiven']], $this->api->callsTo('POST', '/api/v1/clients')[1]['body']);
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
        $this->api->answer('GET', '/api/v1/clients/'.A::id('app'), 200, A::client('app', 'Sample app'));
        $this->get('/admin/clients/'.A::id('app'))->assertOk()->assertDontSee(self::SECRET);
    }

    public function test_an_address_the_api_refuses_comes_back_marked_on_the_form(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.manage']);
        $this->api->answer('POST', '/api/v1/clients', 422, A::refusal('returnAddressRefused', 'A return address must be https.', ['returnAddresses.0' => 'This is not an https address.']));

        $answer = $this->from('/admin/clients/new')->post('/admin/clients', ['name' => 'Sample app', 'returnAddresses' => 'http://app.example.org/signedIn']);

        $this->assertBackWithRefusal($answer, '/admin/clients/new', 'This is not an https address.', 'clientAddresses');
    }

    public function test_a_client_shows_its_form_with_its_addresses(): void
    {
        $this->signInHolding(['system.client.view']);
        $this->api->answer('GET', '/api/v1/clients/'.A::id('app'), 200, A::client('app', 'Sample app', ['https://app.example.org/a', 'https://app.example.org/b']));

        $page = $this->get('/admin/clients/'.A::id('app'));

        self::assertAdminPage($page);
        $page->assertSee("https://app.example.org/a\nhttps://app.example.org/b", false)->assertSee('Remove the client');
    }

    public function test_a_client_the_api_does_not_find_is_not_found(): void
    {
        $this->signInHolding(['system.client.view']);
        $this->api->answer('GET', '/api/v1/clients/'.A::id('other'), 404, A::refusal('notFound', 'There is no such client.'));

        self::assertAdminPage($this->get('/admin/clients/'.A::id('other'))->assertSee('There is no such client.'), 404);
    }

    public function test_changing_a_client_asks_for_a_proof_for_that_client(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.manage']);
        $clientId = A::id('app');

        $answer = $this->sendThroughFreshProof('PATCH', '/api/v1/clients/'.$clientId, 200, A::client('app', 'Renamed app'), '/admin/clients/'.$clientId, 'PATCH', '/admin/clients/'.$clientId, ['name' => 'Renamed app', 'returnAddresses' => 'https://app.example.org/signedIn'], 'changeClient', ['clientId' => $clientId]);

        $answer->assertRedirect('/admin/clients/'.$clientId)->assertSessionHas(AdminAnswers::DONE, 'The client was changed.');
        $this->assertSame(['name' => 'Renamed app', 'returnAddresses' => ['https://app.example.org/signedIn']], $this->api->callsTo('PATCH', '/api/v1/clients/'.$clientId)[1]['body']);
    }

    public function test_removing_a_client_asks_for_a_proof_and_goes_on_to_the_clients(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.manage']);
        $clientId = A::id('app');

        $answer = $this->sendThroughFreshProof('DELETE', '/api/v1/clients/'.$clientId, 204, null, '/admin/clients/'.$clientId, 'DELETE', '/admin/clients/'.$clientId, [], 'removeClient', ['clientId' => $clientId]);

        $answer->assertRedirect('/admin/clients')->assertSessionHas(AdminAnswers::DONE, 'The client was removed.');
    }

    public function test_a_proof_the_api_will_not_ask_for_is_shown_in_its_words(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.manage']);
        $clientId = A::id('app');
        $this->api->answer('DELETE', '/api/v1/clients/'.$clientId, 403, A::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/freshProofRequests', 422, A::refusal('returnAddressRefused', 'This frontend did not register where to come back to.'));
        $this->api->answer('GET', '/api/v1/clients/'.$clientId, 200, A::client('app', 'Sample app'));

        $this->assertBackWithRefusal($this->from('/admin/clients/'.$clientId)->delete('/admin/clients/'.$clientId), '/admin/clients/'.$clientId, 'This frontend did not register where to come back to.');
    }
}
