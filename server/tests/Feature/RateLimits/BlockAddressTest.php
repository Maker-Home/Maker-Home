<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\CallerIdentifier;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The operation blockAddress (docs/design.md SEC-7, SEC-29, SEC-63): a person with the permission blocks
 * an address or a range in one step, audited, and every request from it is refused from then on; a
 * block of the caller's own address is refused with ownAddress unless it is confirmed.
 */
final class BlockAddressTest extends RateLimitsTestCase
{
    public function test_a_block_is_made_audited_and_answered_as_declared_and_not_stored(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressCreate);
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressDelete);
        $network = $this->ownNetwork24();
        $address = $network.'.77';
        $endsAt = now()->addDay()->startOfSecond();

        $response = $this->callOperation('POST', '/api/v1/blockedAddresses', [
            'range' => $address.'/24',
            'reason' => 'A burst of refused sign-ins.',
            'endsAt' => $endsAt->format('Y-m-d\TH:i:sP'),
        ], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'etag', 'range', 'reason', 'blockedByPersonId', 'createdAt', 'endsAt', 'blockedByIntegrationKey'], array_keys((array) $response->json()));
        $response->assertJsonPath('range', $network.'.0/24')
            ->assertJsonPath('reason', 'A burst of refused sign-ins.')
            ->assertJsonPath('blockedByPersonId', $adminId->value)
            ->assertJsonPath('endsAt', $endsAt->utc()->format('Y-m-d\TH:i:s\Z'));
        $id = (string) $response->json('id');
        $this->assertMatchesRegularExpression('/^[0-9A-Za-z]{22}$/', $id);

        $entry = DB::table('audit_entries')->where('record_type', 'blockedAddress')->where('record_public_id', $id)->first();
        $this->assertNotNull($entry);
        $this->assertSame('created', $entry->action);
        $this->assertSame($adminId->value, $entry->actor_person_id);
        $this->assertSame('blockAddress', $entry->operation_id);

        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'addressBlocked');
    }

    public function test_a_block_of_the_callers_own_address_is_refused_until_it_is_confirmed(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressCreate);
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressDelete);
        $address = $this->ownAddress();
        $network = $this->ownNetwork24();
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $before = DB::table('blocked_addresses')->count();

        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $address, 'reason' => 'A slip.'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'ownAddress')->assertJsonStructure(['error' => ['fields' => ['range']]]);
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $address, 'reason' => 'A slip.', 'confirmOwnAddress' => false], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'ownAddress');
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $address, 'reason' => 'A slip.', 'confirmOwnAddress' => 'yes'], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['confirmOwnAddress']]]);
        $this->assertSame($before, DB::table('blocked_addresses')->count());
        $this->callOperation('GET', '/api/v1/rateLimitHits', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $network.'.0/24', 'reason' => 'Not mine.', 'confirmOwnAddress' => true], $as)
            ->assertStatus(201)->assertJsonPath('range', $network.'.0/24');
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $address, 'reason' => 'Meant.', 'confirmOwnAddress' => true], $as)
            ->assertStatus(201)->assertJsonPath('range', $address);
        $this->callOperation('GET', '/api/v1/rateLimitHits', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'addressBlocked');
    }

    public function test_a_range_that_is_not_one_and_an_end_already_past_are_refused_and_nothing_is_made(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressCreate);
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressDelete);
        $before = DB::table('blocked_addresses')->count();

        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => '203.0.113.0/33', 'reason' => 'No.'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['range']]]);
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => 'example.org', 'reason' => 'No.'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['range']]]);
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $this->ownAddress(), 'reason' => 'No.', 'endsAt' => now()->subMinute()->format('Y-m-d\TH:i:sP')], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsAt']]]);
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $this->ownAddress(), 'reason' => ''], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);

        $this->assertSame($before, DB::table('blocked_addresses')->count());
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressCreate);
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressDelete);

        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $this->ownAddress(), 'reason' => 'Why.', 'blockedByPersonId' => $adminId->value], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['blockedByPersonId']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [, $as] = $this->person();
        $body = ['range' => $this->ownAddress(), 'reason' => 'Why.'];

        $this->callOperation('POST', '/api/v1/blockedAddresses', $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('POST', '/api/v1/blockedAddresses', $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_key_alone_is_refused_by_the_permission_function_and_nothing_is_made(): void
    {
        $keyId = $this->ids->next();
        $this->permissions->hold($keyId, Permission::SystemBlockedAddressCreate);
        $this->permissions->hold($keyId, Permission::SystemBlockedAddressDelete);
        $identifier = new class($keyId) implements CallerIdentifier
        {
            /**
             * @param  PublicId  $keyId  The key every call comes with.
             */
            public function __construct(private readonly PublicId $keyId) {}

            /**
             * The key alone.
             *
             * @param  Request  $request  The request.
             */
            #[\Override]
            public function identify(Request $request): Caller
            {
                return new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->keyId);
            }
        };
        $this->app->instance(CallerIdentifier::class, $identifier);
        $before = DB::table('blocked_addresses')->count();

        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $this->ownAddress(), 'reason' => 'Why.'])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')
            ->assertJsonPath('error.devMessage', StandardRefusals::permissionMissing(Permission::SystemBlockedAddressCreate)->devMessage);
        $this->assertSame($before, DB::table('blocked_addresses')->count());
    }

    public function test_an_end_is_taken_as_the_answer_writes_it_with_z_and_with_milliseconds(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressCreate);
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressDelete);
        $first = $this->callOperation('POST', '/api/v1/blockedAddresses', [
            'range' => $this->ownAddress(), 'reason' => 'Echoed.', 'endsAt' => now()->addDay()->startOfSecond()->format('Y-m-d\TH:i:sP'),
        ], $as)->assertStatus(201);
        $written = (string) $first->json('endsAt');
        $this->assertStringEndsWith('Z', $written);

        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $this->ownAddress(), 'reason' => 'Echoed.', 'endsAt' => $written], $as)
            ->assertStatus(201)->assertJsonPath('endsAt', $written);
        $millis = now()->addDay()->startOfSecond()->addMilliseconds(250)->utc();
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $this->ownAddress(), 'reason' => 'Milliseconds.', 'endsAt' => $millis->format('Y-m-d\TH:i:s.v\Z')], $as)
            ->assertStatus(201)->assertJsonPath('endsAt', $millis->format('Y-m-d\TH:i:s\Z'));
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $this->ownAddress(), 'reason' => 'Milliseconds.', 'endsAt' => $millis->format('Y-m-d\TH:i:s.vP')], $as)
            ->assertStatus(201);
    }
}
