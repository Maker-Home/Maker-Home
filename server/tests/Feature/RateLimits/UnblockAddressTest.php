<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Enums\Catalogue\Permission;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;

/**
 * The operation unblockAddress (docs/design.md SEC-7, SEC-29, SEC-10): a block is lifted in one step,
 * audited, and requests from its range are answered again; a block the caller cannot reach is answered
 * exactly as one that does not exist.
 */
final class UnblockAddressTest extends RateLimitsTestCase
{
    public function test_a_lifted_block_answers_again_is_audited_and_cannot_be_lifted_twice(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressCreate);
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressDelete);
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressView);
        $this->permissions->hold($adminId, Permission::SystemSecurityEventView);
        $address = $this->ownAddress();
        $id = $this->block($as, $address);
        $this->permissions->reach($adminId, $id);

        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'addressBlocked');
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);

        $response = $this->callOperation('DELETE', '/api/v1/blockedAddresses/'.$id->value, headers: $as);

        $response->assertStatus(204)->assertContent('');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_type', 'blockedAddress')
            ->where('record_public_id', $id->value)->orderBy('sequence')->pluck('action')->all());
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $as)->assertStatus(200);
        $this->callOperation('DELETE', '/api/v1/blockedAddresses/'.$id->value, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_block_the_caller_cannot_reach_is_answered_as_one_that_does_not_exist(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressCreate);
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressDelete);
        [$otherId, $other] = $this->person();
        $this->permissions->hold($otherId, Permission::SystemBlockedAddressCreate);
        $this->permissions->hold($otherId, Permission::SystemBlockedAddressDelete);
        $id = $this->block($other, $this->ownAddress());
        $this->permissions->reach($otherId, $id);

        $notTheirs = $this->callOperation('DELETE', '/api/v1/blockedAddresses/'.$id->value, headers: $as);
        $missing = $this->callOperation('DELETE', '/api/v1/blockedAddresses/'.$this->ids->next()->value, headers: $as);
        $malformed = $this->callOperation('DELETE', '/api/v1/blockedAddresses/notAnId', headers: $as);

        $notTheirs->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.blockedAddress.delete');
        $missing->assertStatus(403);
        $malformed->assertStatus(403);
        $this->assertSame($missing->getContent(), $notTheirs->getContent());
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $id->value)->count());
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressCreate);
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressDelete);
        $id = $this->block($as, $this->ownAddress());
        $this->permissions->reach($adminId, $id);

        $this->callOperation('DELETE', '/api/v1/blockedAddresses/'.$id->value.'?reason=done', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressCreate);
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressDelete);
        $id = $this->block($as, $this->ownAddress());
        [, $plain] = $this->person();

        $this->callOperation('DELETE', '/api/v1/blockedAddresses/'.$id->value)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('DELETE', '/api/v1/blockedAddresses/'.$id->value, headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * Block an address through the operation.
     *
     * @param  array<string, string>  $as  The blocker's header.
     * @param  string  $address  The address.
     */
    private function block(array $as, string $address): PublicId
    {
        $id = PublicId::fromText((string) $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $address, 'reason' => 'For the test.'], $as)
            ->assertStatus(201)->json('id'));
        $this->assertInstanceOf(PublicId::class, $id);

        return $id;
    }
}
