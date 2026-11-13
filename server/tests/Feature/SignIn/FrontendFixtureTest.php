<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\Catalogue\Permission;
use App\Enums\EnvironmentName;
use App\Enums\IntegrationKeys\IntegrationKeyKind;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\SignIn\ClientService;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\Database\RuntimeEnvironment;
use App\Support\IntegrationKeys\KeyText;
use App\Support\PublicId;
use Database\Fixtures\FrontendFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * A frontend registered with the client id, the secret and the key its environment names (docs/design.md
 * API-14, API-17): how the development environment and the browser stage have a frontend a person can
 * sign in through. The client and the key are accepted as the ones the server gave out would be, loading
 * them again changes nothing, the development values are the ones the development frontend is given, and
 * production refuses a client or a key whose id, secret or text was not made by the random source.
 */
final class FrontendFixtureTest extends SignInTestCase
{
    public function test_a_frontend_registered_with_the_values_it_was_given_signs_a_person_in_and_its_calls_are_accepted(): void
    {
        $given = FrontendCredentials::fresh();
        [$clientId, $secret, $key] = [$given->clientId, $given->clientSecret, $given->frontendKey];
        $returnAddress = 'https://frontend-'.bin2hex(random_bytes(4)).'.localhost:8191/signIn/return';

        $made = $this->app->make(FrontendFixture::class)->registered($clientId, $secret, $key, $returnAddress);

        $this->assertSame($clientId, $made['client']->public_id);
        $this->assertSame([$returnAddress], $made['client']->redirect_uris);
        $this->assertTrue(Hash::check($secret, $made['client']->secret), 'The secret given is the one kept as a hash.');
        $client = ['client' => $made['client'], 'secret' => $secret, 'returnAddress' => $returnAddress];
        $tokens = $this->callers->exchange($client, $this->callers->authorize($this->callers->signedIn()['session'], $client));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: [
            'Authorization' => 'Bearer '.$tokens['access_token'],
            KeyOnlyCallerIdentifier::KEY_HEADER => $key,
        ])->assertStatus(200)->assertJsonPath('clientId', $clientId);
    }

    public function test_registering_the_same_frontend_again_leaves_its_client_and_its_key_as_they_are(): void
    {
        $fixture = $this->app->make(FrontendFixture::class);
        $first = $fixture->development();
        $clients = DB::table('oauth_clients')->count();
        $keys = DB::table('integration_keys')->count();

        $second = $fixture->development();

        $this->assertSame([$first['client']->public_id, $first['integrationKey']->public_id], [$second['client']->public_id, $second['integrationKey']->public_id]);
        $this->assertSame([$clients, $keys], [DB::table('oauth_clients')->count(), DB::table('integration_keys')->count()]);
        $this->assertSame(FrontendFixture::DEVELOPMENT_CLIENT_ID, $first['client']->public_id);
        $this->assertSame([FrontendFixture::DEVELOPMENT_RETURN_ADDRESS], $first['client']->redirect_uris);
    }

    public function test_the_development_values_are_the_ones_the_development_frontend_is_given(): void
    {
        $compose = (string) file_get_contents(dirname(base_path()).'/compose.override.yml');

        $this->assertStringContainsString('MH_CLIENT_ID: '.FrontendFixture::DEVELOPMENT_CLIENT_ID."\n", $compose);
        $this->assertStringContainsString('MH_CLIENT_SECRET: '.FrontendFixture::DEVELOPMENT_CLIENT_SECRET."\n", $compose);
        $this->assertStringContainsString('MH_FRONTEND_KEY: '.FrontendFixture::DEVELOPMENT_KEY."\n", $compose);
        $this->assertStringContainsString('MH_SIGN_IN_URL: https://server.localhost:8191'."\n", $compose);
        $this->assertStringStartsWith('https://frontend.localhost:8191/', FrontendFixture::DEVELOPMENT_RETURN_ADDRESS);
    }

    public function test_the_development_frontend_reaches_the_api_by_a_name_that_is_not_its_own_container(): void
    {
        $compose = (string) file_get_contents(dirname(base_path()).'/compose.override.yml');
        $site = (string) file_get_contents(dirname(base_path()).'/dev/site.conf');

        // An HTTP library answers any name under .localhost with the machine it runs on, so from the
        // frontend's container server.localhost is the frontend itself and no call would arrive.
        $this->assertSame(1, preg_match('/^\s+MH_API_URL: http:\/\/([a-z0-9.-]+)$/m', $compose, $found));
        $name = $found[1] ?? '';
        $this->assertNotSame('', $name);
        $this->assertStringEndsNotWith('localhost', $name);
        $this->assertMatchesRegularExpression('/^\s+'.preg_quote($name, '/').':$/m', $compose, 'The name is a service of the stack.');
        $this->assertMatchesRegularExpression('/server_name server\.localhost '.preg_quote($name, '/').';/', $site, 'The server\'s site answers to the name.');
    }

    public function test_production_registers_no_client_and_makes_no_key_with_values_that_are_given(): void
    {
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Production));
        $this->app->forgetInstance(ClientService::class);
        $this->app->forgetInstance(IntegrationKeyService::class);
        $clients = DB::table('oauth_clients')->count();
        $keys = DB::table('integration_keys')->count();

        foreach ([
            fn (): mixed => $this->app->make(ClientService::class)->registerKnown(PublicId::fromBits(random_bytes(16)), 'a given secret', 'Refused', ['https://refused.example.org/back']),
            fn (): mixed => $this->app->make(FrontendFixture::class)->registered(PublicId::fromBits(random_bytes(16))->value, 'a given secret', FrontendFixture::DEVELOPMENT_KEY, 'https://refused.example.org/back'),
            fn (): mixed => $this->app->make(IntegrationKeyService::class)->makeKnown(
                KeyText::parse('mhk_refusedKey00_'.str_repeat('a', 32)) ?? throw new \LogicException('A key of the right shape.'),
                'Refused', IntegrationKeyKind::Frontend, [Permission::SystemCallerAddressState], PublicId::fromBits(random_bytes(16)),
            ),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Production made a client or a key from values that were given.');
            } catch (\LogicException $refused) {
                $this->assertStringContainsString('only in development and in a test run', $refused->getMessage());
            }
        }
        $this->assertSame([$clients, $keys], [DB::table('oauth_clients')->count(), DB::table('integration_keys')->count()]);
        $this->assertNull((new Client)->newQuery()->where('name', 'Refused')->first());
    }
}
