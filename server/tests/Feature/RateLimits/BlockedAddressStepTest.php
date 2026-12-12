<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\Caller;

/**
 * The pipeline's blocked-address step (docs/design.md SEC-7, SEC-54, SEC-63): a request whose address is
 * in a block that holds is refused as `addressBlocked` before anything else is asked, whatever it asks
 * for, and the refusal is counted; an IPv6 range holds every address in it; a block past its end holds
 * nothing; an address a frontend's key states is judged as the caller's.
 */
final class BlockedAddressStepTest extends RateLimitsTestCase
{
    public function test_every_request_from_a_blocked_range_is_refused_first_and_counted(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemBlockedAddressCreate);
        $this->permissions->grant($adminId, Permission::SystemBlockedAddressDelete);
        $prefix = $this->ownIpv6Prefix();
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $prefix.'::/64', 'reason' => 'Probing.'], $as)->assertStatus(201);

        $this->withServerVariables(['REMOTE_ADDR' => $prefix.':1:2:3:4']);
        $this->callOperation('GET', '/api/v1/noSuchThing')->assertStatus(403)->assertJsonPath('error.code', 'addressBlocked');
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: ['Authorization' => 'Bearer unknownToken'])
            ->assertStatus(403)->assertJsonPath('error.code', 'addressBlocked');

        $row = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::AddressBlocked->value)->where('subject', $prefix.'::/64')->first();
        $this->assertNotNull($row);
        $this->assertSame(2, (int) $row->count);

        $this->withServerVariables(['REMOTE_ADDR' => $this->ownIpv6Prefix().'::1']);
        $this->callOperation('GET', '/api/v1/noSuchThing')->assertStatus(404);
    }

    public function test_a_block_past_its_end_holds_nothing(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemBlockedAddressCreate);
        $this->permissions->grant($adminId, Permission::SystemBlockedAddressDelete);
        $address = $this->ownAddress();
        $this->callOperation('POST', '/api/v1/blockedAddresses', [
            'range' => $address, 'reason' => 'For an hour.', 'endsAt' => now()->addHour()->format('Y-m-d\TH:i:sP'),
        ], $as)->assertStatus(201);
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $this->callOperation('GET', '/api/v1/noSuchThing')->assertStatus(403);

        $this->travel(61)->minutes();

        $this->callOperation('GET', '/api/v1/noSuchThing')->assertStatus(404);
    }

    public function test_an_address_a_frontends_key_states_is_refused_when_it_is_blocked(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemBlockedAddressCreate);
        $this->permissions->grant($adminId, Permission::SystemBlockedAddressDelete);
        $blocked = $this->ownAddress();
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $blocked, 'reason' => 'Abuse.'], $as)->assertStatus(201);
        $keyId = $this->ids->next();
        $this->permissions->grant($keyId, Permission::SystemCallerAddressState);
        $this->callers->accept('frontendKey', new Caller(CredentialType::Token, $adminId, $this->ids->next(), [TokenScope::Everything], $keyId));
        $this->permissions->grant($adminId, Permission::SystemBlockedAddressView);
        $this->permissions->grant($adminId, Permission::SystemSecurityEventView);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);

        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: ['Authorization' => 'Bearer frontendKey', 'MH-Caller-Address' => $blocked])
            ->assertStatus(403)->assertJsonPath('error.code', 'addressBlocked');
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: ['Authorization' => 'Bearer frontendKey', 'MH-Caller-Address' => $this->ownAddress()])
            ->assertStatus(200);
    }
}
