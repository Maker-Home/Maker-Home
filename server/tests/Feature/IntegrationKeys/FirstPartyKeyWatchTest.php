<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\People\Suspensions;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\RateLimits\SecurityEventKind;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAddresses;
use App\Services\SignIn\ClientService;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Refusal;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MemoryLogger;

/**
 * A first-party frontend's key watched more closely than another key (docs/design.md API-17, SEC-28):
 * a call of one from a connection address it has not called from before alerts at once, as an error,
 * where another key's only raises its event; one whose maker is suspended goes on working and is
 * reported once, one security event naming the key and one alert, however often it calls; one whose
 * maker still holds the role is not reported; and removing its client revokes it, on the keys' own audit
 * path, in the same step, leaving the keys of other clients working.
 */
final class FirstPartyKeyWatchTest extends IntegrationKeysTestCase
{
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        foreach ([KeyAddresses::class, IntegrationKeyVerifier::class] as $logs) {
            $this->app->forgetInstance($logs);
        }
    }

    public function test_a_first_party_frontends_key_from_a_new_address_alerts_at_once_and_another_key_does_not(): void
    {
        $maker = $this->systemAdmin();
        $marked = $this->marked($maker);
        $plain = $this->app->make(IntegrationKeyService::class)->make('Frontend', [Permission::SystemCallerAddressState], null, null, $maker->publicId());
        foreach ([$marked, $plain] as $made) {
            $this->callFrom('2001:db8:41::1', $made)->assertStatus(200);
        }
        $this->assertSame([], $this->log->messages('error'), 'The first address a key calls from is no news.');

        foreach ([$marked, $plain] as $made) {
            $this->callFrom('2001:db8:42::1', $made)->assertStatus(200);
        }

        $this->assertSame(['A first-party frontend\'s key called from a new address'], $this->log->messages('error'));
        $this->assertCount(2, array_filter($this->log->messages('warning'), static fn (string $message): bool => $message === 'An integration key called from a new address'), 'Each key raises its own new address.');
    }

    public function test_a_first_party_frontends_key_whose_maker_is_suspended_works_and_is_reported_once(): void
    {
        $maker = $this->systemAdmin();
        $made = $this->marked($maker);
        $this->callFrom($this->address, $made)->assertStatus(200);
        $this->assertSame(0, $this->outlivedEvents($made));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($maker, 'A test of a key outliving its maker', $this->callers->admin()['person']));

        foreach ([1, 2, 3] as $call) {
            $this->callFrom($this->address, $made)->assertStatus(200);
        }

        $this->assertSame(1, $this->outlivedEvents($made), 'One event, however often it calls.');
        $this->assertSame(['A first-party frontend\'s key has outlived its maker and still passes on sign-ins: a current system admin makes a new key and revokes this one'], $this->log->messages('error'));
    }

    public function test_a_key_that_is_no_first_party_frontends_is_not_reported_for_outliving_its_maker(): void
    {
        $maker = $this->systemAdmin();
        $made = $this->app->make(IntegrationKeyService::class)->make('Frontend', [Permission::SystemCallerAddressState], null, null, $maker->publicId());
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($maker, 'A test of a key outliving its maker', $this->callers->admin()['person']));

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
        $this->app->make(SystemAdmins::class)->make($person);

        return $person;
    }

    /**
     * A first-party frontend's key, for a client of its own, made by a person.
     *
     * @param  Person  $maker  Its maker.
     */
    private function marked(Person $maker): MadeKey
    {
        $client = $this->app->make(ClientService::class)->register('Frontend '.$this->ids->next()->value, ['https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return'])->client;

        return $this->app->make(IntegrationKeyService::class)->make('Frontend', [Permission::SystemCallerAddressState, Permission::SystemSignInPass], null, null, $maker->publicId(), $client->public_id);
    }

    /**
     * Call a public operation with a key alone, from an address.
     *
     * @param  string  $address  The connection's address.
     * @param  MadeKey  $made  The key.
     * @return TestResponse<Response>
     */
    private function callFrom(string $address, MadeKey $made): TestResponse
    {
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $response = $this->callOperation('GET', '/api/v1/organization', headers: $this->withKey($made->text->text()));
        $this->withServerVariables(['REMOTE_ADDR' => $this->address]);

        return $response;
    }

    /**
     * How many times a key has been counted as a first-party frontend's that outlived its maker.
     *
     * @param  MadeKey  $made  The key.
     */
    private function outlivedEvents(MadeKey $made): int
    {
        return (int) DB::table('security_events')->where('kind', SecurityEventKind::MarkedKeyOutlivesMaker->value)->where('subject', $made->key->public_id)->sum('count');
    }
}
