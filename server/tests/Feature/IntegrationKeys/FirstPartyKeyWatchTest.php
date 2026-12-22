<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\RateLimits\SecurityEventType;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAddresses;
use App\Services\IntegrationKeys\StoredKeyVerifier;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Services\SignIn\ClientService;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Refusal;
use App\Support\System\AlertHandler;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MemoryLogger;

/**
 * A first-party frontend's key watched more closely than another key (docs/design.md API-17, SEC-28):
 * its first call alerts at once, once for each key, that a key that signs people in went into use and
 * from where; a call of one from a connection address it has not called from before alerts at once as
 * well, where another key's only raises its event; each alert is about the key and the address, so two
 * keys or two addresses are two alerts; the address is the connection's, whatever address the key states,
 * at the API and at the token address alike; and every address of a private network is one. One whose
 * maker is suspended goes on working and is reported once for each spell, one security event naming the
 * key and its maker and one alert, however often it calls: mended and outlived again, or taken over by
 * another admin who then leaves, it is reported again. One whose maker still holds the role is not
 * reported; and removing its client revokes it, on the keys' own audit path, in the same step, leaving
 * the keys of other clients working.
 */
final class FirstPartyKeyWatchTest extends IntegrationKeysTestCase
{
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);
        foreach ([KeyAddresses::class, IntegrationKeyVerifier::class] as $logs) {
            $this->app->forgetInstance($logs);
        }
    }

    public function test_a_first_party_frontends_key_alerts_once_as_it_goes_into_use_and_at_each_new_address_and_another_key_does_not(): void
    {
        $maker = $this->systemAdmin();
        $marked = $this->marked($maker);
        $plain = $this->app->make(IntegrationKeyService::class)->make('Frontend', [Permission::SystemCallerAddressState], null, null, $maker->publicId());
        foreach ([$marked, $plain] as $made) {
            $this->callFrom('2001:db8:41::1', $made)->assertStatus(200);
            $this->callFrom('2001:db8:41::2', $made)->assertStatus(200);
        }
        $this->assertSame([StoredKeyVerifier::WENT_INTO_USE], $this->log->messages('error'), 'The first address of a key that signs people in is told, once; the same /64 again is not.');

        foreach ([$marked, $plain] as $made) {
            $this->callFrom('2001:db8:42::1', $made)->assertStatus(200);
        }

        $this->assertSame([StoredKeyVerifier::WENT_INTO_USE, StoredKeyVerifier::NEW_ADDRESS], $this->log->messages('error'));
        $this->assertSame([
            "integration key {$marked->key->public_id} from 2001:db8:41::/64",
            "integration key {$marked->key->public_id} from 2001:db8:42::/64",
        ], $this->abouts(), 'Each alert names the key and the address it came from.');
        $this->assertCount(2, array_filter($this->log->messages('warning'), static fn (string $message): bool => $message === 'An integration key called from a new address'), 'Each key raises its own new address.');
    }

    public function test_two_keys_that_sign_people_in_are_two_alerts_and_each_goes_into_use_once(): void
    {
        $maker = $this->systemAdmin();
        $first = $this->marked($maker);
        $second = $this->marked($maker);

        foreach ([$first, $second, $first, $second] as $made) {
            $this->callFrom('198.51.100.7', $made)->assertStatus(200);
        }

        $this->assertSame([StoredKeyVerifier::WENT_INTO_USE, StoredKeyVerifier::WENT_INTO_USE], $this->log->messages('error'));
        $this->assertSame([
            "integration key {$first->key->public_id} from 198.51.100.7",
            "integration key {$second->key->public_id} from 198.51.100.7",
        ], $this->abouts());
    }

    public function test_every_address_of_a_private_network_is_one_so_a_container_given_another_raises_nothing(): void
    {
        $made = $this->marked($this->systemAdmin());

        foreach (['172.16.0.5', '172.16.0.9', '10.0.0.4', '192.168.0.20', 'fd00:1::5', '127.0.0.1', '::1'] as $address) {
            $this->callFrom($address, $made)->assertStatus(200);
        }

        $this->assertSame([StoredKeyVerifier::WENT_INTO_USE], $this->log->messages('error'));
        $this->assertSame(["integration key {$made->key->public_id} from ".KeyAddresses::PRIVATE_NETWORK], $this->abouts());
        $this->assertSame([KeyAddresses::PRIVATE_NETWORK], $this->app->make(KeyAddresses::class)->of($made->key));
    }

    public function test_the_alert_follows_the_connections_address_whatever_address_the_key_states(): void
    {
        $made = $this->marked($this->systemAdmin());
        $this->callFrom('198.51.100.20', $made)->assertStatus(200);

        $this->callFrom('203.0.113.66', $made, stated: '198.51.100.20')->assertStatus(200);

        $this->assertSame([StoredKeyVerifier::WENT_INTO_USE, StoredKeyVerifier::NEW_ADDRESS], $this->log->messages('error'));
        $this->assertSame("integration key {$made->key->public_id} from 203.0.113.66", $this->abouts()[1]);
    }

    public function test_at_the_token_address_too_the_alert_follows_the_connections_address(): void
    {
        $made = $this->marked($this->systemAdmin());
        $this->callFrom('198.51.100.30', $made)->assertStatus(200);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77']);

        $this->call('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $made->key->client_id, 'client_secret' => 'not its secret', 'refresh_token' => 'not a renewal'], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_MH_INTEGRATION_KEY' => $made->text->text(),
            'HTTP_'.strtoupper(str_replace('-', '_', TrustedCallerAddress::STATED_ADDRESS_HEADER)) => '198.51.100.30',
        ]);

        $this->assertSame([StoredKeyVerifier::WENT_INTO_USE, StoredKeyVerifier::NEW_ADDRESS], $this->log->messages('error'));
        $this->assertSame("integration key {$made->key->public_id} from 203.0.113.77", $this->abouts()[1]);
    }

    public function test_a_first_party_frontends_key_whose_maker_is_suspended_works_and_is_reported_once(): void
    {
        $maker = $this->systemAdmin();
        $made = $this->marked($maker);
        $this->callFrom($this->address, $made)->assertStatus(200);
        $this->assertSame(0, $this->outlivedEvents($made));
        $this->suspend($maker);

        foreach ([1, 2, 3] as $call) {
            $this->callFrom($this->address, $made)->assertStatus(200);
        }

        $this->assertSame(1, $this->outlivedEvents($made), 'One event, however often it calls.');
        $this->assertSame([StoredKeyVerifier::WENT_INTO_USE, StoredKeyVerifier::OUTLIVES_MAKER], $this->log->messages('error'));
        $this->assertSame("integration key {$made->key->public_id}", $this->abouts()[1]);
    }

    public function test_a_key_outlived_mended_and_outlived_again_is_reported_again(): void
    {
        $maker = $this->systemAdmin();
        $made = $this->marked($maker);
        $this->suspend($maker);
        $this->callFrom($this->address, $made)->assertStatus(200);
        $this->assertTrue($this->app->make(SuspensionRepository::class)->reinstate($maker, ActedBy::person($this->callers->admin()['person'])));
        $this->callFrom($this->address, $made)->assertStatus(200);
        $this->assertSame(0, $this->outlivedEvents($made), 'Mended, the spell is over.');

        $this->suspend($maker);
        $this->callFrom($this->address, $made)->assertStatus(200);
        $this->callFrom($this->address, $made)->assertStatus(200);

        $this->assertSame(1, $this->outlivedEvents($made));
        $this->assertSame(2, $this->outlivedAlerts(), 'Each spell of outliving its maker is told once.');
    }

    public function test_a_key_taken_over_by_another_admin_who_then_leaves_is_reported_again(): void
    {
        $first = $this->systemAdmin();
        $made = $this->marked($first);
        $this->suspend($first);
        $this->callFrom($this->address, $made)->assertStatus(200);
        $second = $this->systemAdmin();
        $replaced = $this->app->make(IntegrationKeyService::class)->replace($made->key, $second->publicId());
        $this->assertInstanceOf(MadeKey::class, $replaced);
        $this->callFrom($this->address, $replaced)->assertStatus(200);
        $this->assertSame(1, $this->outlivedAlerts());

        $this->suspend($second);
        $this->callFrom($this->address, $replaced)->assertStatus(200);

        $this->assertSame(2, $this->outlivedAlerts(), 'A new maker who leaves is a new report.');
        $this->assertSame(2, (int) DB::table('security_events')->where('type', SecurityEventType::MarkedKeyOutlivesMaker->value)->where('subject', 'like', $made->key->public_id.' %')->count(), 'One claim for each maker.');
    }

    public function test_a_key_that_is_no_first_party_frontends_is_not_reported_for_outliving_its_maker(): void
    {
        $maker = $this->systemAdmin();
        $made = $this->app->make(IntegrationKeyService::class)->make('Frontend', [Permission::SystemCallerAddressState], null, null, $maker->publicId());
        $this->suspend($maker);

        $this->callFrom($this->address, $made)->assertStatus(200);

        $this->assertSame(0, $this->outlivedEvents($made));
        $this->assertSame([], $this->log->messages('error'));
    }

    public function test_removing_a_client_revokes_its_keys_in_the_same_step_and_leaves_the_others(): void
    {
        $maker = $this->systemAdmin();
        $made = $this->marked($maker);
        $other = $this->marked($maker);
        $client = $this->app->make(ClientService::class)->find((string) $made->key->client_id);
        $this->assertInstanceOf(Client::class, $client);
        $this->callFrom($this->address, $made)->assertStatus(200);

        $this->app->make(ClientService::class)->remove($client);

        $this->callFrom($this->address, $made)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callFrom($this->address, $other)->assertStatus(200);
        $this->assertNotNull(DB::table('integration_keys')->where('public_id', $made->key->public_id)->value('revoked_at'));
        $this->assertSame(1, $this->entries($made->key->public_id, 'updated'), 'The revoking is on the keys\' audit path.');
        $this->assertSame([['integrationKeyId' => $made->key->public_id, 'madeByPersonId' => $maker->public_id]], $this->announced(HookName::IntegrationKeyRevoked));
    }

    /**
     * A person who is a system admin, whose starting role holds the mark.
     */
    private function systemAdmin(): Person
    {
        $person = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($person);

        return $person;
    }

    /**
     * Suspend a person, as another admin.
     *
     * @param  Person  $person  The person.
     */
    private function suspend(Person $person): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($person, 'A test of a key outliving its maker', ActedBy::person($this->callers->admin()['person'])));
    }

    /**
     * A first-party frontend's key, for a client of its own, made by a person.
     *
     * @param  Person  $maker  Its maker.
     */
    private function marked(Person $maker): MadeKey
    {
        $client = $this->app->make(ClientService::class)->register('Frontend '.$this->ids->next()->value, ['https://frontend-'.bin2hex(random_bytes(4)).'.example.org/sign-in/return'])->client;

        return $this->app->make(IntegrationKeyService::class)->make('Frontend', [Permission::SystemCallerAddressState, Permission::SystemSignInPass], null, null, $maker->publicId(), $client->public_id);
    }

    /**
     * Call a public operation with a key alone, from an address, stating another where one is given.
     *
     * @param  string  $address  The connection's address.
     * @param  MadeKey  $made  The key.
     * @param  ?string  $stated  The address the key states for its caller; null for none.
     * @return TestResponse<Response>
     */
    private function callFrom(string $address, MadeKey $made, ?string $stated = null): TestResponse
    {
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $headers = $this->withKey($made->text->text());
        if ($stated !== null) {
            $headers[TrustedCallerAddress::STATED_ADDRESS_HEADER] = $stated;
        }
        $response = $this->callOperation('GET', '/api/v1/organization', headers: $headers);
        $this->withServerVariables(['REMOTE_ADDR' => $this->address]);

        return $response;
    }

    /**
     * What each error line was about, in order.
     *
     * @return list<string>
     */
    private function abouts(): array
    {
        $abouts = [];
        foreach ($this->log->entries() as $entry) {
            if ($entry['level'] === 'error') {
                $abouts[] = (string) ($entry['context'][AlertHandler::ABOUT] ?? '');
            }
        }

        return $abouts;
    }

    /**
     * How many times a key has been counted now as a first-party frontend's that outlived its maker.
     *
     * @param  MadeKey  $made  The key.
     */
    private function outlivedEvents(MadeKey $made): int
    {
        return (int) DB::table('security_events')->where('type', SecurityEventType::MarkedKeyOutlivesMaker->value)->where('subject', $made->key->public_id.' '.$made->key->made_by_person)->sum('count');
    }

    /**
     * How many times a key that outlived its maker has alerted.
     */
    private function outlivedAlerts(): int
    {
        return count(array_filter($this->log->messages('error'), static fn (string $message): bool => $message === StoredKeyVerifier::OUTLIVES_MAKER));
    }
}
