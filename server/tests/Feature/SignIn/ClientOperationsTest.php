<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\SignIn\FreshProofs;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\ClientService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * The operations listClients, registerClient, readClient, changeClient and removeClient (docs/design.md
 * API-14, API-17, SEC-59): a system admin registers a client with a fresh proof given for that one call,
 * sees its secret once, and changes or removes it. The client personal tokens are issued through is
 * never listed or read.
 */
final class ClientOperationsTest extends SignInTestCase
{
    public function test_registering_a_client_asks_a_proof_each_time_and_shows_the_secret_once(): void
    {
        $admin = $this->admin(Permission::SystemClientManage);
        $body = ['name' => 'Sample frontend', 'returnAddresses' => ['https://frontend.example.org/signedIn']];
        $this->callOperation('POST', '/api/v1/clients', $body, $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');
        $this->prove($admin, 'registerClient', []);

        $response = $this->callOperation('POST', '/api/v1/clients', $body, $admin['headers']);

        $response->assertStatus(201)->assertJsonPath('client.name', 'Sample frontend')->assertJsonPath('client.returnAddresses', ['https://frontend.example.org/signedIn']);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $secret = (string) $response->json('secret');
        $stored = (new Client)->newQuery()->where('public_id', $response->json('client.id'))->firstOrFail();
        $this->assertNotSame($secret, $stored->secret);
        $this->assertTrue(Hash::check($secret, $stored->secret), 'The secret is kept as a hash.');
        $this->assertStringNotContainsString($secret, $this->trail());
        $this->assertStringNotContainsString($stored->secret, $this->trail(), 'Even the hash is only named in the trail.');
        $this->callOperation('POST', '/api/v1/clients', $body, $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');
    }

    public function test_clients_are_listed_and_read_and_the_personal_tokens_client_is_neither(): void
    {
        $viewer = $this->admin(Permission::SystemClientView);
        $client = $this->callers->client();
        $this->callers->withPersonalToken();
        $personalClient = $this->app->make(ClientService::class)->personalAccessClient();

        $list = $this->callOperation('GET', '/api/v1/clients?limit=200', headers: $viewer['headers']);
        $read = $this->callOperation('GET', '/api/v1/clients/'.$client['client']->public_id, headers: $viewer['headers']);

        $list->assertStatus(200);
        $ids = array_column((array) $list->json('items'), 'id');
        $this->assertContains($client['client']->public_id, $ids);
        $this->assertNotContains($personalClient->public_id, $ids);
        $read->assertStatus(200)->assertJsonPath('id', $client['client']->public_id)->assertJsonPath('returnAddresses', [$client['returnAddress']]);
        $this->assertArrayNotHasKey('secret', (array) $read->json());
        $this->callOperation('GET', '/api/v1/clients/'.$personalClient->public_id, headers: $viewer['headers'])->assertStatus(404);
    }

    public function test_changing_a_client_asks_a_proof_for_that_client_and_changes_what_is_sent(): void
    {
        $admin = $this->admin(Permission::SystemClientManage);
        $client = $this->callers->client();
        $other = $this->callers->client();
        $path = '/api/v1/clients/'.$client['client']->public_id;
        $this->prove($admin, 'changeClient', ['clientId' => $other['client']->public_id]);
        $this->callOperation('PATCH', $path, ['name' => 'Renamed'], $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');
        $this->prove($admin, 'changeClient', ['clientId' => $client['client']->public_id]);

        $response = $this->callOperation('PATCH', $path, ['returnAddresses' => ['https://elsewhere.example.org/back']], $admin['headers']);

        $response->assertStatus(200)->assertJsonPath('returnAddresses', ['https://elsewhere.example.org/back'])->assertJsonPath('name', $client['client']->name);
        $this->assertSame(1, $this->entries('client', $client['client']->public_id, 'updated'));
    }

    public function test_a_removed_client_is_found_no_more(): void
    {
        $admin = $this->admin(Permission::SystemClientManage, Permission::SystemClientView);
        $client = $this->callers->client();
        $path = '/api/v1/clients/'.$client['client']->public_id;

        $response = $this->callOperation('DELETE', $path, headers: $admin['headers']);

        $response->assertStatus(204);
        $this->callOperation('GET', $path, headers: $admin['headers'])->assertStatus(404);
        $this->callOperation('DELETE', $path, headers: $admin['headers'])->assertStatus(404);
        $this->assertTrue((bool) DB::table('oauth_clients')->where('public_id', $client['client']->public_id)->value('revoked'), 'It is kept, revoked.');
    }

    public function test_each_refuses_a_caller_without_the_permission_and_an_undeclared_field(): void
    {
        $plain = $this->callers->signedIn();
        $admin = $this->admin(Permission::SystemClientManage, Permission::SystemClientView);
        $client = $this->callers->client();
        $path = '/api/v1/clients/'.$client['client']->public_id;

        $this->callOperation('GET', '/api/v1/clients', headers: $plain['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $path, headers: $plain['headers'])->assertStatus(403);
        $this->callOperation('DELETE', $path, headers: $plain['headers'])->assertStatus(403);
        $this->callOperation('GET', '/api/v1/clients?name=x', headers: $admin['headers'])->assertStatus(400);
        $this->callOperation('GET', $path.'?full=1', headers: $admin['headers'])->assertStatus(400);
        $this->callOperation('DELETE', $path.'?now=1', headers: $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/clients', ['name' => 'X', 'returnAddresses' => ['https://x.example.org/'], 'secret' => 'mine'], $admin['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['secret']]]);
        $this->callOperation('POST', '/api/v1/clients', ['name' => 'X', 'returnAddresses' => ['not an address']], $admin['headers'])->assertStatus(400);
        $this->callOperation('PATCH', $path, [], $admin['headers'])->assertStatus(400);
        $this->callOperation('PATCH', $path, ['name' => 'X', 'grantTypes' => ['password']], $admin['headers'])->assertStatus(400);
        $this->callOperation('GET', $path, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('name', $client['client']->name);
    }

    /**
     * A person signed in who holds some permissions.
     *
     * @param  Permission  ...$permissions  What they hold.
     * @return array{person: Person, session: SignInSession, client: Client, secret: string, token: string, refreshToken: string, headers: array<string, string>}
     */
    private function admin(Permission ...$permissions): array
    {
        $admin = $this->callers->admin();
        foreach ($permissions as $permission) {
            $this->permissions->hold($admin['person']->publicId(), $permission);
        }

        return $admin;
    }

    /**
     * Ask for a fresh proof through the API and give it as the sign-in page would.
     *
     * @param  array{client: Client, headers: array<string, string>}  $caller  The caller.
     * @param  string  $operationId  The operation.
     * @param  array<string, string>  $pathParameters  Its path parameters.
     */
    private function prove(array $caller, string $operationId, array $pathParameters): void
    {
        $asked = $this->callOperation('POST', '/api/v1/freshProofRequests', [
            'operationId' => $operationId,
            'pathParameters' => (object) $pathParameters,
            'returnAddress' => $caller['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $caller['headers']);
        $asked->assertStatus(201);
        $proofs = $this->app->make(FreshProofs::class);
        $proof = $proofs->awaiting((string) $asked->json('id'));
        $this->assertNotNull($proof);
        $proofs->give($proof, SignInFactor::AuthenticatorCode);
    }

    /**
     * Everything the audit trail holds, as text.
     */
    private function trail(): string
    {
        return json_encode([DB::table('audit_entries')->get(), DB::table('audit_sensitive_values')->get()], JSON_THROW_ON_ERROR);
    }
}
