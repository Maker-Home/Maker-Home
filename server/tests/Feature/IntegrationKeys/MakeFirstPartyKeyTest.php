<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\ClientService;
use App\Support\ActedBy;
use Illuminate\Support\Facades\DB;

/**
 * makeIntegrationKey for a first-party frontend (docs/design.md API-17, API-13, PRM-12): the mark,
 * `system.signIn.pass`, is given to a frontend's key beside stating the caller's address and nothing
 * else, by a maker who holds it, as the starting system admin role does; such a key names the registered
 * client it serves in `clientId`, which no other key may name; a client not on file, or removed, is an
 * unknown reference; and the key's answer, read and listed, says that it is a first-party frontend's and
 * which client it serves; making one is announced as a key that signs people in. A holding limited to
 * one record never gives the mark. Replacing a marked key is checked as making it: refused to an admin
 * who does not hold the mark, whose old text still works, and given to a system admin, the key keeping
 * its id, its client and its mark. Whatever is refused writes nothing.
 */
final class MakeFirstPartyKeyTest extends IntegrationKeysTestCase
{
    public function test_a_first_party_frontends_key_is_made_for_a_registered_client_and_its_answer_says_so(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState, Permission::SystemSignInPass]);
        $client = $this->client();

        $made = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Frontend', 'permissions' => ['system.callerAddress.state', 'system.signIn.pass'], 'clientId' => $client->public_id], $admin['headers']);

        $made->assertStatus(201)->assertJsonPath('integrationKey.firstParty', true)->assertJsonPath('integrationKey.clientId', $client->public_id)->assertJsonPath('integrationKey.type', 'frontend');
        $id = (string) $made->json('integrationKey.id');
        $key = $this->app->make(IntegrationKeyService::class)->find($id);
        $this->assertSame([$client->public_id, IntegrationKeyType::Frontend], [$key?->client_id, $key?->type()]);
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$id, headers: $admin['headers'])->assertStatus(200)
            ->assertJsonPath('firstParty', true)->assertJsonPath('clientId', $client->public_id)->assertJsonPath('outlivesMaker', false);
        $listed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/integrationKeys?limit=200', headers: $admin['headers'])->assertStatus(200)->json('items'), static fn (mixed $item): bool => is_array($item) && $item['id'] === $id));
        $this->assertSame([[true, $client->public_id]], array_map(static fn (array $item): array => [$item['firstParty'], $item['clientId']], $listed));
        $this->assertSame([['integrationKeyId' => $id, 'type' => 'frontend', 'readsPersonalData' => false, 'firstParty' => true, 'madeByPersonId' => $admin['personId']]], $this->announced(HookName::IntegrationKeyCreated));
    }

    public function test_any_other_key_says_it_is_no_first_party_frontends_and_names_no_client(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);

        foreach ([['system.callerAddress.state'], ['system.job.view', 'system.scheduledJob.view']] as $permissions) {
            $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key', 'permissions' => $permissions], $admin['headers'])
                ->assertStatus(201)->assertJsonPath('integrationKey.firstParty', false)->assertJsonPath('integrationKey.clientId', null);
        }
    }

    public function test_the_mark_needs_a_client_and_a_client_needs_the_mark(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState, Permission::SystemSignInPass]);
        $client = $this->client()->public_id;
        $before = DB::table('integration_keys')->count();

        foreach ([
            'the mark and no client' => ['permissions' => ['system.callerAddress.state', 'system.signIn.pass']],
            'a frontend\'s key with no mark and a client' => ['permissions' => ['system.callerAddress.state'], 'clientId' => $client],
            'a general key and a client' => ['permissions' => ['system.job.view', 'system.scheduledJob.view'], 'clientId' => $client],
        ] as $what => $body) {
            $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Refused', ...$body], $admin['headers'])
                ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['clientId']]]);
            $this->assertSame($before, DB::table('integration_keys')->count(), "Nothing is made for {$what}.");
        }
        $this->assertSame([], $this->announced(HookName::IntegrationKeyCreated));
    }

    public function test_the_mark_fits_only_beside_stating_the_callers_address(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState, Permission::SystemSignInPass]);
        $client = $this->client()->public_id;

        foreach ([['system.signIn.pass'], ['system.signIn.pass', 'system.job.view', 'system.scheduledJob.view'], ['system.callerAddress.state', 'system.signIn.pass', 'system.job.view', 'system.scheduledJob.view']] as $permissions) {
            $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Refused', 'permissions' => $permissions, 'clientId' => $client], $admin['headers'])
                ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['permissions']]]);
        }
    }

    public function test_a_client_not_registered_or_removed_is_an_unknown_reference(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState, Permission::SystemSignInPass]);
        $removed = $this->client();
        $this->app->make(ClientService::class)->remove($removed);
        $before = DB::table('integration_keys')->count();

        foreach ([$this->ids->next()->value, $removed->public_id] as $clientId) {
            $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Refused', 'permissions' => ['system.callerAddress.state', 'system.signIn.pass'], 'clientId' => $clientId], $admin['headers'])
                ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['clientId']]]);
        }
        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Refused', 'permissions' => ['system.callerAddress.state', 'system.signIn.pass'], 'clientId' => 'not an id'], $admin['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['clientId']]]);

        $this->assertSame($before, DB::table('integration_keys')->count());
    }

    public function test_no_key_is_saved_for_a_client_removed_after_it_was_checked(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState, Permission::SystemSignInPass]);
        $removed = $this->client();
        $this->assertTrue($this->app->make(KeyGrantRules::class)->clientFor([Permission::SystemCallerAddressState, Permission::SystemSignInPass], $removed->public_id));
        $this->app->make(ClientService::class)->remove($removed);
        $before = DB::table('integration_keys')->count();

        try {
            $this->app->make(IntegrationKeyService::class)->make('Late', [Permission::SystemCallerAddressState, Permission::SystemSignInPass], null, null, $admin['person']->publicId(), $removed->public_id);
            $this->fail('A key was saved for a client removed meanwhile.');
        } catch (\LogicException $refused) {
            $this->assertStringContainsString('registered and not removed', $refused->getMessage());
        }

        $this->assertSame($before, DB::table('integration_keys')->count());
    }

    public function test_a_maker_who_does_not_hold_the_mark_cannot_give_it(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);
        $before = DB::table('integration_keys')->count();

        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Refused', 'permissions' => ['system.callerAddress.state', 'system.signIn.pass'], 'clientId' => $this->client()->public_id], $admin['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');

        $this->assertSame($before, DB::table('integration_keys')->count());
    }

    public function test_the_starting_system_admin_role_makes_a_first_party_frontends_key(): void
    {
        $role = $this->app->make(RoleService::class)->firstCarrying(Permission::SystemGlobalAdmin);
        $this->assertInstanceOf(Role::class, $role);
        $signedIn = $this->callers->admin();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, ActedBy::system()));

        $made = $this->makeKey($signedIn['headers'], ['system.callerAddress.state', 'system.signIn.pass'], ['clientId' => $this->client()->public_id]);

        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $signedIn['headers'])->assertStatus(200)->assertJsonPath('outlivesMaker', false);
    }

    public function test_a_holding_limited_to_one_record_never_gives_the_mark(): void
    {
        $listId = $this->limitedToAList();
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);
        $this->giveSystemAdminLimitedTo($admin['person'], $listId);
        $before = DB::table('integration_keys')->count();

        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Refused', 'permissions' => ['system.callerAddress.state', 'system.signIn.pass'], 'clientId' => $this->client()->public_id], $admin['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');

        $this->assertSame($before, DB::table('integration_keys')->count());
    }

    public function test_replacing_a_marked_key_is_refused_to_an_admin_without_the_mark_and_its_text_still_works(): void
    {
        $maker = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState, Permission::SystemSignInPass]);
        $made = $this->makeKey($maker['headers'], ['system.callerAddress.state', 'system.signIn.pass'], ['clientId' => $this->client()->public_id]);
        $withoutTheMark = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);

        $this->callOperation('POST', '/api/v1/integrationKeys/'.$made['id'].'/replace', headers: $withoutTheMark['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');

        $this->assertSame($made['id'], $this->app->make(IntegrationKeyVerifier::class)->verify($made['key'], $this->address, null)?->id->value, 'The key keeps its text.');
        $this->assertSame(0, $this->entries($made['id'], 'updated'));
        $this->assertSame([], $this->announced(HookName::IntegrationKeyReplaced));
    }

    public function test_a_system_admin_replaces_a_marked_key_which_keeps_its_id_its_client_and_its_mark(): void
    {
        $maker = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState, Permission::SystemSignInPass]);
        $client = $this->client();
        $made = $this->makeKey($maker['headers'], ['system.callerAddress.state', 'system.signIn.pass'], ['clientId' => $client->public_id]);
        $replacer = $this->callers->admin();
        $this->app->make(SystemAdmins::class)->make($replacer['person']);

        $replaced = $this->callOperation('POST', '/api/v1/integrationKeys/'.$made['id'].'/replace', headers: $replacer['headers']);

        $replaced->assertStatus(201)->assertJsonPath('integrationKey.id', $made['id'])->assertJsonPath('integrationKey.firstParty', true)->assertJsonPath('integrationKey.clientId', $client->public_id);
        $verifier = $this->app->make(IntegrationKeyVerifier::class);
        $this->assertNull($verifier->verify($made['key'], $this->address, null), 'The old text stops at once.');
        $this->assertSame($made['id'], $verifier->verify((string) $replaced->json('key'), $this->address, null)?->id->value, 'The new text is the same key, so the browsers it opened still name it.');
    }

    /**
     * A client of this test's own, registered.
     */
    private function client(): Client
    {
        return $this->app->make(ClientService::class)->register('Frontend '.$this->ids->next()->value, ['https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return'])->client;
    }
}
