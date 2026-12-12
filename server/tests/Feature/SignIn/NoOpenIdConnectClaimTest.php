<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\People\PersonMerger;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInFactor;
use App\Http\Controllers\System\SecurityContactFile;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Support\PublicId;
use App\Support\System\SystemSettings;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Nothing the server answers claims OpenID Connect before that layer exists (docs/design.md SSO-1,
 * SSO-10, API-14, D100). Neither discovery document is served, the authorization address refuses the
 * `openid` scope, and the token address gives no identity token. What the layer would need kept open
 * holds: a person's id is a subject a relying party may keep, 22 ASCII characters, and a merge changes
 * neither record's id. Each address that answers not found is looked at beside one the server does
 * serve under the same prefix, so a test that reached nothing would fail.
 */
final class NoOpenIdConnectClaimTest extends SignInTestCase
{
    public function test_no_discovery_document_is_served(): void
    {
        $this->settings->set(SystemSettings::SECURITY_CONTACT, 'security@example.org');
        $this->get(SecurityContactFile::ADDRESS)->assertStatus(200);

        $this->get('/.well-known/openid-configuration')->assertStatus(404);
        $this->get('/.well-known/oauth-authorization-server')->assertStatus(404);
    }

    public function test_the_authorization_address_refuses_the_openid_scope(): void
    {
        $client = $this->callers->client();
        $session = $this->callers->signedIn(client: $client)['session'];
        [, $challenge] = $this->pkce();
        $codesBefore = DB::table('oauth_auth_codes')->where('user_id', $session->public_id)->count();
        $browser = $this->actingAs($session, 'signIn');

        $openid = $browser->get($this->authorizeAddress($client, $challenge, 'openid'));
        $alongside = $browser->get($this->authorizeAddress($client, $challenge, 'openid everything'));

        $openid->assertStatus(400)->assertJsonPath('error', 'invalid_scope');
        $alongside->assertStatus(400)->assertJsonPath('error', 'invalid_scope');
        $this->assertSame($codesBefore, DB::table('oauth_auth_codes')->where('user_id', $session->public_id)->count(), 'No code is issued.');
    }

    public function test_the_token_address_gives_no_identity_token(): void
    {
        $person = $this->people->withSignIn();
        $session = $this->app->make(SignInSessionRepository::class)->start($person, SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
        $client = $this->callers->client();
        [$verifier, $challenge] = $this->pkce();
        $state = 'state-'.Str::random(16);

        $authorized = $this->actingAs($session, 'signIn')->get($this->authorizeAddress($client, $challenge, 'everything', $state));
        $authorized->assertStatus(302);
        parse_str((string) parse_url((string) $authorized->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertIsString($query['code'] ?? null);
        $exchanged = $this->tokenAddress([
            'grant_type' => 'authorization_code',
            'client_id' => $client['client']->public_id,
            'client_secret' => $client['secret'],
            'redirect_uri' => $client['returnAddress'],
            'code' => $query['code'],
            'code_verifier' => $verifier,
        ]);

        $exchanged->assertStatus(200);
        $this->assertIsString($exchanged->json('access_token'), 'The exchange gave a token, so its answer is the one read.');
        $this->assertArrayNotHasKey('id_token', (array) $exchanged->json());
        $renewed = $this->tokenAddress([
            'grant_type' => 'refresh_token',
            'client_id' => $client['client']->public_id,
            'client_secret' => $client['secret'],
            'refresh_token' => (string) $exchanged->json('refresh_token'),
        ]);
        $renewed->assertStatus(200);
        $this->assertIsString($renewed->json('access_token'));
        $this->assertArrayNotHasKey('id_token', (array) $renewed->json());
    }

    public function test_a_persons_id_is_a_subject_that_a_merge_does_not_change(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->withSignIn();
        $keptId = $kept->public_id;
        $mergedId = $merged->public_id;
        foreach ([$keptId, $mergedId] as $id) {
            $this->assertSame(PublicId::LENGTH, strlen($id));
            $this->assertMatchesRegularExpression('/^[0-9A-Za-z]{22}\z/', $id, 'A subject is ASCII and at most 255 characters.');
        }

        $result = $this->app->make(PersonMerger::class)->merge($kept, $merged, $merged);

        $this->assertInstanceOf(Person::class, $result);
        $this->assertSame($keptId, $result->public_id);
        $this->assertSame($keptId, $this->publicIdOf($kept), 'The kept record keeps its own id.');
        $this->assertSame($mergedId, $this->publicIdOf($merged), 'The merged record is not deleted and keeps its own id.');
    }

    /**
     * A person's id, read again from the database.
     *
     * @param  Person  $person  The person as the test holds it.
     */
    private function publicIdOf(Person $person): string
    {
        return (new Person)->newQuery()->whereKey($person->id)->value('public_id');
    }

    /**
     * A verifier and its S256 challenge.
     *
     * @return array{0: string, 1: string}
     */
    private function pkce(): array
    {
        $verifier = Str::random(64);

        return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
    }

    /**
     * The authorization address a client sends a browser to, with the scope it asks for.
     *
     * @param  array{client: Client, secret: string, returnAddress: string}  $client  The client.
     * @param  string  $challenge  The PKCE challenge.
     * @param  string  $scope  The scope asked for, scopes apart by a space.
     * @param  ?string  $state  The client's state; null for a fresh one.
     */
    private function authorizeAddress(array $client, string $challenge, string $scope, ?string $state = null): string
    {
        return '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client']->public_id,
            'redirect_uri' => $client['returnAddress'],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => $state ?? 'state-'.Str::random(16),
            'scope' => $scope,
        ]);
    }
}
