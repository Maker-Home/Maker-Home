<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\Catalogue\Permission;
use App\Enums\EnvironmentName;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\SignIn\ClientService;
use App\Services\SignIn\FingerprintClientRepository;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Dev\DevelopmentCredentials;
use App\Support\Dev\DevelopmentSite;
use App\Support\IntegrationKeys\KeyText;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SignIn\FrontendReturnAddresses;
use Database\Fixtures\FrontendFixture;
use Database\Fixtures\SampleAdminFixture;
use Illuminate\Config\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\Database\ClassDatabaseOfItsOwn;
use Tests\Support\Dev\DevelopmentFiles;

/**
 * A frontend registered with the client id, the secret and the key its environment names (docs/design.md
 * API-14, API-17): how the development environment and the browser stage have a frontend a person can
 * sign in through. The client returns to the sign-in's address and to the reauthentication's, the client and
 * the key are accepted as the ones the server gave out would be, loading them again changes nothing but
 * a return address the client lacks, the development frontend returns to the address the site is reached by
 * as well as to its name and never to a loopback address, the development values are the ones the
 * development frontend is given, and
 * production refuses a client or a key whose id, secret or text was not made by the random source. The
 * key passes on sign-ins for its client alone, the development one made by the sample admin so it has not
 * outlived its maker; loading the samples revokes the development key from before the mark, once, and
 * says that the development key passes on sign-ins. Another client it registers is not first-party: it
 * returns to the one address given, holds no key, and the code it is given for a person signed in is
 * exchanged with its own secret. Where the development key was revoked, or its client removed, loading
 * them again changes nothing and says what to run instead. Outside development the development key and
 * the development client's secret, whose texts the repository holds, are refused at use whatever their
 * rows say.
 */
final class FrontendFixtureTest extends SignInTestCase
{
    use ClassDatabaseOfItsOwn;

    public function test_a_frontend_registered_with_the_values_it_was_given_signs_a_person_in_and_its_calls_are_accepted(): void
    {
        $given = FrontendCredentials::fresh();
        [$clientId, $secret, $key] = [$given->clientId, $given->clientSecret, $given->frontendKey];
        $returnAddress = 'https://frontend-'.bin2hex(random_bytes(4)).'.localhost:8191/signIn/return';

        $made = $this->app->make(FrontendFixture::class)->registered($clientId, $secret, $key, $returnAddress);

        $this->assertSame($clientId, $made['client']->public_id);
        $this->assertSame(FrontendReturnAddresses::withReauthentications([$returnAddress]), $made['client']->redirect_uris);
        $this->assertTrue($made['client']->secretMatches($secret), 'The secret given is the one kept as a fingerprint.');
        $client = ['client' => $made['client'], 'secret' => $secret, 'returnAddress' => $returnAddress];
        $tokens = $this->callers->exchange($client, $this->callers->authorize($this->callers->signedIn()['session'], $client));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: [
            'Authorization' => 'Bearer '.$tokens['access_token'],
            KeyOnlyCallerIdentifier::KEY_HEADER => $key,
        ])->assertStatus(200)->assertJsonPath('clientId', $clientId);
    }

    public function test_another_client_returns_to_its_one_address_holds_no_key_and_exchanges_a_code_with_its_secret(): void
    {
        $returnAddress = 'https://another-'.bin2hex(random_bytes(4)).'.localhost:8191/signedIn';

        $made = $this->app->make(FrontendFixture::class)->otherClient($returnAddress);

        $this->assertSame([$returnAddress], $made['client']->redirect_uris);
        $this->assertSame([], $this->app->make(IntegrationKeyService::class)->liveKeysServing($made['client']->public_id), 'No key names the client.');
        $tokens = $this->callers->exchange($made, $this->callers->authorize($this->callers->signedIn()['session'], $made));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$tokens['access_token']])
            ->assertStatus(200)->assertJsonPath('clientId', $made['client']->public_id);
    }

    public function test_a_frontend_registered_with_the_values_it_was_given_passes_on_sign_ins_for_its_client_alone(): void
    {
        $given = FrontendCredentials::fresh();

        $made = $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.localhost:8191/signIn/return');

        $this->assertSame([Permission::SystemCallerAddressState, Permission::SystemSignInPass], $made['integrationKey']->givenPermissions());
        $this->assertSame([IntegrationKeyType::Frontend, $given->clientId], [$made['integrationKey']->type(), $made['integrationKey']->client_id]);
    }

    public function test_the_development_frontends_key_is_made_by_the_sample_admin_and_has_not_outlived_its_maker(): void
    {
        $made = $this->app->make(FrontendFixture::class)->development();
        $this->assertNotInstanceOf(Refusal::class, $made);

        $key = $made['integrationKey'];
        $this->assertSame([Permission::SystemCallerAddressState, Permission::SystemSignInPass], $key->givenPermissions());
        $this->assertSame(FrontendFixture::DEVELOPMENT_CLIENT_ID, $key->client_id);
        $this->assertSame($this->app->make(SampleAdminFixture::class)->sampleAdmin()->public_id, $key->made_by_person);
        $this->assertFalse($this->app->make(IntegrationKeyService::class)->standingOf($key)->outlivesMaker);
        $this->assertSame($key->public_id, $this->app->make(IntegrationKeyService::class)->liveKeyOf(FrontendFixture::DEVELOPMENT_KEY)?->public_id);
    }

    public function test_the_development_key_from_before_the_mark_is_revoked_once_when_the_samples_are_loaded(): void
    {
        $keys = $this->app->make(IntegrationKeyService::class);
        $fixture = $this->app->make(FrontendFixture::class);
        DB::beginTransaction();
        try {
            $earlier = $keys->makeKnown(KeyText::parse(FrontendFixture::EARLIER_DEVELOPMENT_KEY) ?? throw new \LogicException('The earlier key has the shape of a key.'), 'Reference frontend', [Permission::SystemCallerAddressState], $this->people->person()->publicId())->key;

            $first = $fixture->development();
            $this->assertNotInstanceOf(Refusal::class, $first);
            $second = $fixture->development();
            $this->assertNotInstanceOf(Refusal::class, $second);

            $this->assertSame($earlier->public_id, $first['revoked']?->public_id);
            $this->assertNull($keys->liveKeyOf(FrontendFixture::EARLIER_DEVELOPMENT_KEY), 'The earlier key no longer works.');
            $this->assertNull($second['revoked'], 'Nothing is revoked the second time.');
            $this->assertNotNull($keys->liveKeyOf(FrontendFixture::DEVELOPMENT_KEY));
        } finally {
            DB::rollBack();
        }
    }

    public function test_loading_the_samples_says_the_development_key_passes_on_sign_ins(): void
    {
        [$exit, $output] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(0, $exit, $output);
        $this->assertSame(1, substr_count($output, 'The development frontend\'s key passes on sign-ins: whoever reaches this server can sign people in through the operations of a first-party frontend with it, since its text is in the repository.'));
    }

    public function test_registering_the_same_frontend_again_leaves_its_client_and_its_key_as_they_are(): void
    {
        config(['app.url' => 'https://server.localhost:8192', 'app.development.second_address' => null]);
        $fixture = $this->app->make(FrontendFixture::class);
        $this->nameAlone($fixture);
        $first = $fixture->development();
        $this->assertNotInstanceOf(Refusal::class, $first);
        $clients = DB::table('oauth_clients')->count();
        $keys = DB::table('integration_keys')->count();

        $second = $fixture->development();
        $this->assertNotInstanceOf(Refusal::class, $second);

        $this->assertSame([$first['client']->public_id, $first['integrationKey']->public_id], [$second['client']->public_id, $second['integrationKey']->public_id]);
        $this->assertSame([$clients, $keys], [DB::table('oauth_clients')->count(), DB::table('integration_keys')->count()]);
        $this->assertSame(FrontendFixture::DEVELOPMENT_CLIENT_ID, $first['client']->public_id);
        $this->assertSame([FrontendFixture::DEVELOPMENT_RETURN_ADDRESS, 'https://frontend.localhost:8191/reauthentication/return', 'https://frontend.localhost:8191/checkout/return', 'https://frontend.localhost:8191/checkout/cancel'], $first['client']->redirect_uris);
    }

    public function test_the_development_frontend_returns_to_its_name_alone_when_no_address_is_configured(): void
    {
        config(['app.url' => 'https://server.localhost:8192', 'app.development.second_address' => null]);
        $fixture = $this->app->make(FrontendFixture::class);
        $this->nameAlone($fixture);

        $made = $fixture->development();
        $this->assertNotInstanceOf(Refusal::class, $made);

        $this->assertSame(['https://frontend.localhost:8191/signIn/return', 'https://frontend.localhost:8191/reauthentication/return', 'https://frontend.localhost:8191/checkout/return', 'https://frontend.localhost:8191/checkout/cancel'], $made['client']->redirect_uris);
        $this->assertSame(FrontendFixture::DEVELOPMENT_RETURN_ADDRESS, DevelopmentSite::frontendReturnAddress(DevelopmentSite::FRONTEND_HOST));
    }

    public function test_the_development_frontend_also_returns_to_the_address_the_site_is_reached_by(): void
    {
        config(['app.url' => 'https://192.0.2.1:8192', 'app.development.second_address' => null]);
        $fixture = $this->app->make(FrontendFixture::class);
        $this->nameAlone($fixture);
        $made = $fixture->development();
        $this->assertNotInstanceOf(Refusal::class, $made);
        $first = $made['client']->redirect_uris;

        try {
            $loadedAgain = $fixture->development();
            $this->assertNotInstanceOf(Refusal::class, $loadedAgain);
            $again = $loadedAgain['client']->redirect_uris;
            $client = ['client' => $made['client'], 'secret' => FrontendFixture::DEVELOPMENT_CLIENT_SECRET, 'returnAddress' => 'https://192.0.2.1:8191/signIn/return'];
            $token = $this->callers->exchange($client, $this->callers->authorize($this->callers->signedIn()['session'], $client))['access_token'];
        } finally {
            // The development client is one for the whole run, so it is given back its own two addresses.
            $this->app->make(ClientService::class)->change($made['client'], null, FrontendReturnAddresses::withReauthentications([FrontendFixture::DEVELOPMENT_RETURN_ADDRESS]));
        }

        $both = [
            'https://frontend.localhost:8191/signIn/return', 'https://frontend.localhost:8191/reauthentication/return',
            'https://frontend.localhost:8191/checkout/return', 'https://frontend.localhost:8191/checkout/cancel',
            'https://192.0.2.1:8191/signIn/return', 'https://192.0.2.1:8191/reauthentication/return',
            'https://192.0.2.1:8191/checkout/return', 'https://192.0.2.1:8191/checkout/cancel',
        ];
        $this->assertSame($both, $first);
        $this->assertSame($both, $again, 'Loading the samples again adds nothing.');
        $this->assertNotSame('', $token, 'A sign-in returns to the address.');
    }

    public function test_the_development_frontend_returns_to_both_addresses_when_a_second_is_set(): void
    {
        config(['app.url' => 'https://192.0.2.1:8192', 'app.development.second_address' => '192.0.2.1']);
        $fixture = $this->app->make(FrontendFixture::class);
        $this->nameAlone($fixture);
        $made = $fixture->development();
        $this->assertNotInstanceOf(Refusal::class, $made);
        $first = $made['client']->redirect_uris;

        try {
            $loadedAgain = $fixture->development();
            $this->assertNotInstanceOf(Refusal::class, $loadedAgain);
            $again = $loadedAgain['client']->redirect_uris;
            $client = ['client' => $made['client'], 'secret' => FrontendFixture::DEVELOPMENT_CLIENT_SECRET, 'returnAddress' => 'https://192.0.2.1:8191/signIn/return'];
            $token = $this->callers->exchange($client, $this->callers->authorize($this->callers->signedIn()['session'], $client))['access_token'];
        } finally {
            // The development client is one for the whole run, so it is given back its own addresses.
            $this->app->make(ClientService::class)->change($made['client'], null, FrontendReturnAddresses::withReauthentications([FrontendFixture::DEVELOPMENT_RETURN_ADDRESS]));
        }

        $all = [
            'https://frontend.localhost:8191/signIn/return', 'https://frontend.localhost:8191/reauthentication/return',
            'https://frontend.localhost:8191/checkout/return', 'https://frontend.localhost:8191/checkout/cancel',
            'https://192.0.2.1:8191/signIn/return', 'https://192.0.2.1:8191/reauthentication/return',
            'https://192.0.2.1:8191/checkout/return', 'https://192.0.2.1:8191/checkout/cancel',
            'https://192.0.2.1:8191/signIn/return', 'https://192.0.2.1:8191/reauthentication/return',
            'https://192.0.2.1:8191/checkout/return', 'https://192.0.2.1:8191/checkout/cancel',
        ];
        $this->assertSame($all, $first);
        $this->assertSame($all, $again, 'Loading the samples again adds nothing.');
        $this->assertNotSame('', $token, 'A sign-in returns to the second address.');
    }

    public function test_a_second_address_alone_is_never_registered(): void
    {
        config(['app.url' => 'https://server.localhost:8192', 'app.development.second_address' => '192.0.2.1']);

        $made = $this->app->make(FrontendFixture::class)->development();
        $this->assertNotInstanceOf(Refusal::class, $made);

        $this->assertSame(['https://frontend.localhost:8191/signIn/return', 'https://frontend.localhost:8191/reauthentication/return', 'https://frontend.localhost:8191/checkout/return', 'https://frontend.localhost:8191/checkout/cancel'], $made['client']->redirect_uris);
    }

    public function test_a_loopback_address_is_never_registered(): void
    {
        config(['app.url' => 'https://127.0.0.1:8192']);

        $made = $this->app->make(FrontendFixture::class)->development();
        $this->assertNotInstanceOf(Refusal::class, $made);

        $this->assertSame(['https://frontend.localhost:8191/signIn/return', 'https://frontend.localhost:8191/reauthentication/return', 'https://frontend.localhost:8191/checkout/return', 'https://frontend.localhost:8191/checkout/cancel'], $made['client']->redirect_uris);
    }

    public function test_a_frontend_registered_with_only_its_sign_in_return_is_given_its_reauthentications_return_when_registered_again(): void
    {
        $given = FrontendCredentials::fresh();
        $returnAddress = 'https://frontend-'.bin2hex(random_bytes(4)).'.localhost:8191/signIn/return';
        $id = PublicId::fromText($given->clientId);
        $this->assertInstanceOf(PublicId::class, $id);
        $clients = $this->app->make(ClientService::class);
        $kept = $clients->registerKnown($id, $given->clientSecret, 'Reference frontend', [$returnAddress])->client;
        $changes = DB::table('audit_entries')->where('record_type', 'client')->where('record_public_id', $given->clientId)->where('action', 'updated');

        $made = $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, $returnAddress);
        $again = $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, $returnAddress);

        $reauthenticationReturn = str_replace('/signIn/return', '/reauthentication/return', $returnAddress);
        $this->assertSame($kept->id, $made['client']->id, 'The client is the one registered before.');
        $this->assertSame([$returnAddress, $reauthenticationReturn, FrontendReturnAddresses::checkoutReturn($returnAddress), FrontendReturnAddresses::checkoutCancel($returnAddress)], $clients->find($given->clientId)?->redirect_uris);
        $this->assertSame(1, $changes->count(), 'The change is written on the audit path, once.');
        $this->assertSame([$returnAddress, $reauthenticationReturn, FrontendReturnAddresses::checkoutReturn($returnAddress), FrontendReturnAddresses::checkoutCancel($returnAddress)], $again['client']->redirect_uris);
    }

    public function test_the_reauthentications_return_is_registered_on_the_host_its_sign_in_returns_to(): void
    {
        $this->assertSame('https://frontend.localhost:8191/reauthentication/return', FrontendFixture::reauthenticationReturnAddress(FrontendFixture::DEVELOPMENT_RETURN_ADDRESS));
        $this->assertSame('https://frontend.localhost/reauthentication/return', FrontendFixture::reauthenticationReturnAddress('https://frontend.localhost/signIn/return'));
    }

    public function test_a_frontend_client_kept_under_a_slow_hash_is_given_the_secret_named_and_signs_a_person_in_again(): void
    {
        $given = FrontendCredentials::fresh();
        $returnAddress = 'https://frontend-'.bin2hex(random_bytes(4)).'.localhost:8191/signIn/return';
        $fixture = $this->app->make(FrontendFixture::class);
        $made = $fixture->registered($given->clientId, $given->clientSecret, $given->frontendKey, $returnAddress)['client'];
        $slow = Hash::make($given->clientSecret);
        DB::transaction(static function () use ($made, $slow): void {
            $made->setRawAttributes([...$made->getAttributes(), 'secret' => $slow]);
            $made->save();
        });
        $this->assertFalse($made->secretMatches($given->clientSecret), 'A value kept under the slow hash matches no secret.');

        $again = $fixture->registered($given->clientId, $given->clientSecret, $given->frontendKey, $returnAddress)['client'];

        $this->assertSame($made->public_id, $again->public_id);
        $this->assertTrue($again->secretMatches($given->clientSecret));
        $client = ['client' => $again, 'secret' => $given->clientSecret, 'returnAddress' => $returnAddress];
        $this->assertNotSame('', $this->callers->exchange($client, $this->callers->authorize($this->callers->signedIn()['session'], $client))['access_token'], 'The secret named exchanges a code again.');
    }

    public function test_the_development_values_are_the_ones_the_development_frontend_is_given(): void
    {
        $compose = DevelopmentFiles::composeOverride();

        $this->assertStringContainsString('MH_CLIENT_ID: '.FrontendFixture::DEVELOPMENT_CLIENT_ID."\n", $compose);
        $this->assertStringContainsString('MH_CLIENT_SECRET: '.FrontendFixture::DEVELOPMENT_CLIENT_SECRET."\n", $compose);
        $this->assertStringContainsString('MH_FRONTEND_KEY: '.FrontendFixture::DEVELOPMENT_KEY."\n", $compose);
        $this->assertStringNotContainsString('MH_SIGN_IN_URL', $compose, 'The frontend signs people in on its own pages, and never sends a browser to the server.');
        $this->assertStringStartsWith('https://frontend.localhost:8191/', FrontendFixture::DEVELOPMENT_RETURN_ADDRESS);
        $this->assertStringContainsString('MH_SERVER_URL: https://server.localhost:8192'."\n", $compose);

        $atAddress = DevelopmentFiles::composeOverride(['MH_DEV_ADDRESS' => '192.0.2.1']);
        $this->assertStringContainsString('MH_SERVER_URL: https://192.0.2.1:8192'."\n", $atAddress);
        $this->assertSame('192.0.2.1', (new DevelopmentSite(new Repository(['app' => ['url' => 'https://192.0.2.1:8192']])))->signInAddress(), 'The server reads the address back from its own.');

        $atBoth = DevelopmentFiles::composeOverride(['MH_DEV_ADDRESS' => '192.0.2.1', 'MH_DEV_SECOND_ADDRESS' => '192.0.2.1']);
        $this->assertStringContainsString('MH_SERVER_URL: https://192.0.2.1:8192'."\n", $atBoth, 'The frontend reaches the server at the first address.');
        $this->assertStringNotContainsString('MH_SIGN_IN_URL', $atBoth, 'The frontend never sends a browser to the server.');
        $this->assertStringContainsString('MH_FRONTEND_ADDRESSES: https://frontend.localhost:8191,https://192.0.2.1:8191,https://192.0.2.1:8191'."\n", $atBoth, 'Each origin the client returns to.');
        preg_match('/^            MH_DEV_SECOND_ADDRESS: "([^"]*)"$/m', DevelopmentFiles::service($atBoth, 'mh-server'), $given);
        $server = new DevelopmentSite(new Repository(['app' => ['url' => 'https://192.0.2.1:8192', 'development' => ['second_address' => $given[1] ?? null]]]));
        $this->assertSame(['192.0.2.1', '192.0.2.1'], $server->signInAddresses(), 'The server reads the second address from what its container is given.');
    }

    public function test_the_development_frontend_reaches_the_api_by_a_name_that_is_not_its_own_container(): void
    {
        $compose = DevelopmentFiles::composeOverride();
        $site = DevelopmentFiles::read('dev/site.conf');

        // An HTTP library answers any name under .localhost with the machine it runs on, so from the
        // frontend's container server.localhost is the frontend itself and no call would arrive.
        $this->assertSame(1, preg_match('/^\s+MH_API_URL: http:\/\/([a-z0-9.-]+)$/m', $compose, $found));
        $name = $found[1] ?? '';
        $this->assertNotSame('', $name);
        $this->assertStringEndsNotWith('localhost', $name);
        $this->assertMatchesRegularExpression('/^\s+'.preg_quote($name, '/').':$/m', $compose, 'The name is a service of the stack.');
        $this->assertSame('/srv/makerhome/server/public', DevelopmentFiles::rootFor($site, 80, $name), 'The server\'s site answers to the name over HTTP.');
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
                'Refused', [Permission::SystemCallerAddressState], PublicId::fromBits(random_bytes(16)),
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

    public function test_where_a_frontends_key_was_revoked_or_its_client_removed_the_fixture_says_what_to_run(): void
    {
        $fixture = $this->app->make(FrontendFixture::class);
        $given = FrontendCredentials::fresh();
        $made = $fixture->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        $this->assertNull($fixture->goneAlready($given->clientId, $given->frontendKey));
        $this->app->make(IntegrationKeyService::class)->revoke($made['integrationKey']);

        $revoked = $fixture->goneAlready($given->clientId, $given->frontendKey);

        $this->assertInstanceOf(Refusal::class, $revoked);
        $this->assertStringContainsString('mh client add-key --client='.$given->clientId, $revoked->message);
        $this->assertStringContainsString('MH_FRONTEND_KEY', $revoked->message);

        $this->app->make(ClientService::class)->remove($made['client']);
        $removed = $fixture->goneAlready($given->clientId, $given->frontendKey);

        $this->assertInstanceOf(Refusal::class, $removed);
        $this->assertStringContainsString('mh client add --frontend-key --own-sign-in-pages', $removed->message);
    }

    public function test_outside_development_the_development_key_and_client_secret_are_refused_at_use(): void
    {
        $made = $this->app->make(FrontendFixture::class)->development();
        $this->assertNotInstanceOf(Refusal::class, $made);
        $this->assertNotNull($this->app->make(IntegrationKeyService::class)->liveKeyOf(FrontendFixture::DEVELOPMENT_KEY));
        $this->assertTrue($this->app->make(FingerprintClientRepository::class)->validateClient(FrontendFixture::DEVELOPMENT_CLIENT_ID, FrontendFixture::DEVELOPMENT_CLIENT_SECRET, 'refresh_token'));

        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Production));
        foreach ([DevelopmentCredentials::class, IntegrationKeyService::class, ClientService::class, FingerprintClientRepository::class] as $holds) {
            $this->app->forgetInstance($holds);
        }

        $this->assertNull($this->app->make(IntegrationKeyService::class)->liveKeyOf(FrontendFixture::DEVELOPMENT_KEY));
        $this->assertFalse($this->app->make(FingerprintClientRepository::class)->validateClient(FrontendFixture::DEVELOPMENT_CLIENT_ID, FrontendFixture::DEVELOPMENT_CLIENT_SECRET, 'refresh_token'));
    }

    public function test_the_development_fingerprints_are_of_the_values_the_samples_make(): void
    {
        $this->assertSame(DevelopmentCredentials::KEY_FINGERPRINTS, [hash('sha256', FrontendFixture::DEVELOPMENT_KEY), hash('sha256', FrontendFixture::EARLIER_DEVELOPMENT_KEY)]);
        $this->assertSame(DevelopmentCredentials::CLIENT_SECRET_FINGERPRINT, hash('sha256', FrontendFixture::DEVELOPMENT_CLIENT_SECRET));
    }

    /**
     * Give the development client, one for the whole run, its name's addresses alone, as a run on a
     * machine with no development address leaves it: an earlier test of the run, or the server's own
     * configuration where the site is reached by an address, may have added that address's.
     *
     * @param  FrontendFixture  $fixture  The fixture that registers the development frontend.
     */
    private function nameAlone(FrontendFixture $fixture): void
    {
        $made = $fixture->development();
        $this->assertNotInstanceOf(Refusal::class, $made);
        $this->app->make(ClientService::class)->change($made['client'], null, FrontendReturnAddresses::withReauthentications([FrontendFixture::DEVELOPMENT_RETURN_ADDRESS]));
    }
}
