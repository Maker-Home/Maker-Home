<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\SignIn\ReauthenticationRepository;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\Reauthentication as ReauthenticationRecord;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\ClientService;
use Illuminate\Support\Facades\DB;
use Tests\Support\TableText;

/**
 * The operations listClients, registerClient, readClient, changeClient and removeClient (docs/design.md
 * API-14, API-17, SEC-59): a system admin registers a client behind a standing reauthentication, which then covers
 * the next such action for its time, sees its secret once, and changes or removes it. The client personal tokens are issued through is
 * never listed or read.
 */
final class ClientOperationsTest extends SignInTestCase
{
    public function test_registering_a_client_asks_a_standing_reauthentication_and_shows_the_secret_once(): void
    {
        $admin = $this->admin();
        $body = ['name' => 'Sample frontend', 'returnAddresses' => ['https://frontend.example.org/signedIn']];
        $this->callOperation('POST', '/api/v1/clients', $body, $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->prove($admin, 'registerClient', []);

        $response = $this->callOperation('POST', '/api/v1/clients', $body, $admin['headers']);

        $response->assertStatus(201)->assertJsonPath('client.name', 'Sample frontend')->assertJsonPath('client.returnAddresses', ['https://frontend.example.org/signedIn']);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $secret = (string) $response->json('secret');
        $stored = (new Client)->newQuery()->where('public_id', $response->json('client.id'))->firstOrFail();
        $this->assertNotSame($secret, $stored->secret);
        $this->assertSame(hash('sha256', $secret), $stored->secret, 'The secret is kept as its fingerprint, never as a slow hash.');
        $this->assertFalse($this->trailHolds($secret));
        $this->assertFalse($this->trailHolds($stored->secret), 'Even the fingerprint is only named in the trail.');
        $this->callOperation('POST', '/api/v1/clients', $body, $admin['headers'])->assertStatus(201);
    }

    public function test_clients_are_listed_and_read_and_the_personal_tokens_client_is_neither(): void
    {
        $viewer = $this->admin();
        $client = $this->callers->client();
        $this->callers->withPersonalToken();
        $personalClient = $this->app->make(ClientService::class)->personalAccessClient();

        // Every page is followed: the clients other tests of the run left come before this one.
        $ids = [];
        $cursor = null;
        do {
            $list = $this->callOperation('GET', '/api/v1/clients?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $viewer['headers'])->assertStatus(200);
            $ids = [...$ids, ...array_column((array) $list->json('items'), 'id')];
            $cursor = $list->json('nextCursor');
        } while (is_string($cursor));
        $read = $this->callOperation('GET', '/api/v1/clients/'.$client['client']->public_id, headers: $viewer['headers']);

        $this->assertContains($client['client']->public_id, $ids);
        $this->assertNotContains($personalClient->public_id, $ids);
        $read->assertStatus(200)->assertJsonPath('id', $client['client']->public_id)->assertJsonPath('returnAddresses', [$client['returnAddress']]);
        $this->assertArrayNotHasKey('secret', (array) $read->json());
        $this->callOperation('GET', '/api/v1/clients/'.$personalClient->public_id, headers: $viewer['headers'])->assertStatus(404);
    }

    public function test_changing_a_client_asks_a_standing_reauthentication_which_one_given_for_another_client_covers_and_changes_what_is_sent(): void
    {
        $admin = $this->admin();
        $client = $this->callers->client();
        $other = $this->callers->client();
        $path = '/api/v1/clients/'.$client['client']->public_id;
        $this->callOperation('PATCH', $path, ['name' => 'Renamed'], $this->withTagOf($path, $admin['headers']))->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->prove($admin, 'changeClient', ['clientId' => $other['client']->public_id]);

        $response = $this->callOperation('PATCH', $path, ['returnAddresses' => ['https://elsewhere.example.org/back']], $this->withTagOf($path, $admin['headers']));

        $response->assertStatus(200)->assertJsonPath('returnAddresses', ['https://elsewhere.example.org/back'])->assertJsonPath('name', $client['client']->name);
        $this->assertSame(1, $this->entries('client', $client['client']->public_id, 'updated'));
    }

    public function test_removing_a_client_asks_a_standing_reauthentication_and_it_is_found_no_more(): void
    {
        $admin = $this->admin();
        $client = $this->callers->client();
        $path = '/api/v1/clients/'.$client['client']->public_id;
        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $admin['headers']))->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertFalse((bool) DB::table('oauth_clients')->where('public_id', $client['client']->public_id)->value('revoked'));
        $this->prove($admin, 'removeClient', ['clientId' => $client['client']->public_id]);

        $response = $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $admin['headers']));

        $response->assertStatus(204);
        $this->callOperation('GET', $path, headers: $admin['headers'])->assertStatus(404);
        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $admin['headers']))->assertStatus(404);
        $this->assertTrue((bool) DB::table('oauth_clients')->where('public_id', $client['client']->public_id)->value('revoked'), 'It is kept, revoked.');
    }

    public function test_each_refuses_a_caller_without_the_permission_and_an_undeclared_field(): void
    {
        $plain = $this->callers->signedIn();
        $admin = $this->admin();
        $client = $this->callers->client();
        $path = '/api/v1/clients/'.$client['client']->public_id;

        $this->callOperation('GET', '/api/v1/clients', headers: $plain['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $path, headers: $plain['headers'])->assertStatus(403);
        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $plain['headers']))->assertStatus(403);
        $this->callOperation('GET', '/api/v1/clients?name=x', headers: $admin['headers'])->assertStatus(400);
        $this->callOperation('GET', $path.'?full=1', headers: $admin['headers'])->assertStatus(400);
        $this->callOperation('DELETE', $path.'?now=1', headers: $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/clients', ['name' => 'X', 'returnAddresses' => ['https://x.example.org/'], 'secret' => 'mine'], $admin['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['secret']]]);
        $this->callOperation('POST', '/api/v1/clients', ['name' => 'X', 'returnAddresses' => ['not an address']], $admin['headers'])->assertStatus(400);
        $this->callOperation('PATCH', $path, [], $this->withTagOf($path, $admin['headers']))->assertStatus(400);
        $this->callOperation('PATCH', $path, ['name' => 'X', 'grantTypes' => ['password']], $this->withTagOf($path, $admin['headers']))->assertStatus(400);
        $this->callOperation('GET', $path, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('name', $client['client']->name);
    }

    public function test_a_return_address_is_https_with_no_fragment_no_user_part_and_no_loopback_ip_where_a_client_is_registered_or_changed(): void
    {
        $admin = $this->admin();
        $client = $this->callers->client();
        $refused = [
            'http://frontend.example.org/signedIn',
            'https://frontend.example.org/signedIn#there',
            'https://someone@frontend.example.org/signedIn',
            'https://someone:secret@frontend.example.org/signedIn',
            'https://127.0.0.1:8000/back',
            'https://127.1.2.3/back',
            'https://[::1]:8000/back',
            'https://[::ffff:127.0.0.1]/back',
            'custom-scheme://frontend.example.org/signedIn',
        ];

        foreach ($refused as $address) {
            $this->prove($admin, 'registerClient', []);
            $this->callOperation('POST', '/api/v1/clients', ['name' => 'Refused', 'returnAddresses' => [$address]], $admin['headers'])
                ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['returnAddresses.0']]]);
            $this->prove($admin, 'changeClient', ['clientId' => $client['client']->public_id]);
            $this->callOperation('PATCH', '/api/v1/clients/'.$client['client']->public_id, ['returnAddresses' => [$address]], $this->withTagOf('/api/v1/clients/'.$client['client']->public_id, $admin['headers']))
                ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['returnAddresses.0']]]);
        }
        $this->prove($admin, 'registerClient', []);
        $this->callOperation('POST', '/api/v1/clients', ['name' => 'Development frontend', 'returnAddresses' => ['https://frontend.localhost:8191/signIn/return']], $admin['headers'])
            ->assertStatus(201)->assertJsonPath('client.returnAddresses', ['https://frontend.localhost:8191/signIn/return']);
        $this->assertSame([$client['returnAddress']], (new Client)->newQuery()->whereKey($client['client']->public_id)->firstOrFail()->redirect_uris);
    }

    public function test_the_authorization_address_refuses_a_registered_address_at_another_port(): void
    {
        $returnAddress = 'https://ported-'.bin2hex(random_bytes(4)).'.example.org:8443/signedIn';
        $registered = $this->app->make(ClientService::class)->register('Ported client', [$returnAddress]);
        $session = $this->callers->signedIn()['session'];
        $query = static fn (string $address): string => '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $registered->client->public_id,
            'redirect_uri' => $address,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'state-of-the-ported-client',
            'scope' => 'everything',
        ]);

        $elsewhere = $this->actingAs($session, 'signIn')->get($query(str_replace(':8443/', ':9443/', $returnAddress)));
        $exact = $this->actingAs($session, 'signIn')->get($query($returnAddress));

        $elsewhere->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        $exact->assertStatus(302);
        $this->assertStringStartsWith($returnAddress.'?', (string) $exact->headers->get('Location'));
    }

    public function test_the_list_pages_through_clients_made_in_one_second_and_skips_none(): void
    {
        $viewer = $this->admin();
        $this->travelTo(now()->startOfSecond()->addMicroseconds(250_000));
        $made = [];
        for ($i = 0; $i < 3; $i++) {
            $made[] = $this->callers->client()['client']->public_id;
        }
        $this->travelBack();

        $seen = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/clients?limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $viewer['headers'])->assertStatus(200);
            $seen = [...$seen, ...array_column((array) $page->json('items'), 'id')];
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null && array_diff($made, $seen) !== []);

        $this->assertEqualsCanonicalizing($made, array_values(array_intersect($seen, $made)), 'Every client made in that second is listed, each once.');
        $this->assertSame(count($seen), count(array_unique($seen)));
    }

    /**
     * A system admin signed in with a second factor just proven: their role gives every client permission.
     *
     * @return array{person: Person, session: SignInSession, client: Client, secret: string, token: string, refreshToken: string, headers: array<string, string>}
     */
    private function admin(): array
    {
        return $this->systemAdmin();
    }

    /**
     * Ask for a reauthentication through the API and give it as the sign-in page would.
     *
     * @param  array{session: SignInSession, client: Client, headers: array<string, string>}  $caller  The caller.
     * @param  string  $operationId  The operation.
     * @param  array<string, string>  $pathParameters  Its path parameters.
     */
    private function prove(array $caller, string $operationId, array $pathParameters): void
    {
        $asked = $this->callOperation('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => $operationId,
            'pathParameters' => (object) $pathParameters,
            'returnAddress' => $caller['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $caller['headers']);
        $asked->assertStatus(201);
        $reauthentications = $this->app->make(ReauthenticationRepository::class);
        $reauthentication = $reauthentications->findPendingForBrowser((string) $asked->json('id'), $caller['session']);
        $this->assertNotNull($reauthentication);
        $this->assertInstanceOf(ReauthenticationRecord::class, $reauthentications->grant($reauthentication, $caller['session'], SignInFactor::AuthenticatorCode));
    }

    /**
     * Whether anything the audit trail holds carries the text.
     *
     * @param  string  $text  The text looked for.
     */
    private function trailHolds(string $text): bool
    {
        return TableText::anyHolds(['audit_entries', 'audit_sensitive_values'], $text);
    }
}
