<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Roles\ChangeGivenRoleRequest;
use App\Http\Requests\Roles\ChangeRoleRequest;
use App\Http\Requests\Roles\CreateRoleRequest;
use App\Http\Requests\Roles\GiveRoleRequest;
use App\Http\Requests\Roles\ListGivenRolesRequest;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeyColumnChecks;

/**
 * An integration key given the global admin permission works the roles (docs/design.md PRM-3, PRM-4,
 * PRM-7, API-22, AUD-1): it makes, changes and retires a role, and gives, changes and ends a holding, each
 * with the key as the audit entry's actor. A holding it gives names the key as who gave it and no person,
 * so it never reads as the command line's, and the key is named only to a caller who may see integration
 * keys. A key acts within its maker's authority: it never gives, changes or ends its maker's holding, nor
 * raises a role its maker holds. Under the roles' lock it is asked again whether it still holds the global
 * admin permission. A person's call, by a personal token or beside the frontend's key, names the person.
 * Until the migration that keeps the key has run, a key's grant is refused and a person's is taken.
 */
final class KeyRolesTest extends KeyActsTestCase
{
    private const array NO_LEVELS = ['members' => 'none', 'money' => 'none', 'events' => 'none', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'];

    /**
     * The form requests the operations of this test bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [PagedListRequest::class, CreateRoleRequest::class, ChangeRoleRequest::class, GiveRoleRequest::class, ChangeGivenRoleRequest::class, ListGivenRolesRequest::class];
    }

    public function test_a_key_gives_a_role_once_and_the_holding_names_the_key_and_no_person(): void
    {
        $made = $this->globalAdminKey();
        $person = $this->people->withSignIn();
        $role = $this->plainRole();
        $headers = $this->headersOf($made);

        $first = $this->giveThrough($person->public_id, $role, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store');
        $second = $this->giveThrough($person->public_id, $role, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'), 'The repeat answers the holding the first gave.');
        $grant = $this->stored(RoleGrant::class)->where('public_id', $first->json('id'))->sole();
        $this->assertSame([null, $made->key->id], [$grant->given_by_person_id, $grant->given_by_integration_key_id]);
        $this->assertSame(1, $this->stored(RoleGrant::class)->where('person_id', $person->id)->where('role_id', $role->id)->count());
        $this->assertActorIsTheKey($grant->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'role_grants', $grant->id, 'given', $person->id);
    }

    public function test_a_keys_holding_is_named_to_a_reader_who_may_see_keys_and_never_as_the_command_lines(): void
    {
        $made = $this->globalAdminKey();
        $person = $this->people->withSignIn();
        $role = $this->plainRole();
        $this->giveThrough($person->public_id, $role, $this->headersOf($made))->assertStatus(201);
        $byCommandLine = $this->people->withSignIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($byCommandLine, $role, null, ActedBy::system()));
        [, $seeing] = $this->signedIn([Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView]);
        [, $own] = $this->signedIn([], $person);

        $seen = $this->holdingsOf($role, $seeing);
        $unseen = (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $own)->assertStatus(200)->json('roles');

        $this->assertSame([null, $made->key->public_id], [$seen[$person->public_id]['givenByPersonId'], $seen[$person->public_id]['givenByIntegrationKeyId']]);
        $this->assertSame([null, null], [$seen[$byCommandLine->public_id]['givenByPersonId'], $seen[$byCommandLine->public_id]['givenByIntegrationKeyId']], 'The command line names neither.');
        $this->assertCount(1, $unseen, 'The holder reads their own holding.');
        $this->assertIsArray($unseen[0]);
        $this->assertSame($role->public_id, $unseen[0]['role']['id']);
        $this->assertArrayNotHasKey('givenByIntegrationKeyId', $unseen[0], 'A holder who may not see keys is not given the key.');
    }

    public function test_a_key_makes_changes_and_retires_a_role_and_each_entry_names_the_key(): void
    {
        $made = $this->globalAdminKey();
        $headers = $this->headersOf($made);

        $created = $this->callOperation('POST', '/api/v1/roles', ['name' => 'Helpers '.bin2hex(random_bytes(3)), 'levels' => [...self::NO_LEVELS, 'events' => 'view'], 'permissionsApart' => []], $headers)->assertStatus(201);
        $roleId = (string) $created->json('id');
        $this->assertActorIsTheKey($roleId, $made);
        $this->callOperation('PATCH', '/api/v1/roles/'.$roleId, ['name' => 'Renamed '.bin2hex(random_bytes(3))], $this->withTagOf('/api/v1/roles/'.$roleId, $headers))->assertStatus(200);
        $this->assertActorIsTheKey($roleId, $made);
        $this->callOperation('DELETE', '/api/v1/roles/'.$roleId, headers: $this->withTagOf('/api/v1/roles/'.$roleId, $headers))->assertStatus(204);

        $this->assertNotNull($this->stored(Role::class)->where('public_id', $roleId)->sole()->retired_at);
        $this->assertActorIsTheKey($roleId, $made);
    }

    public function test_a_key_changes_and_ends_another_persons_holding(): void
    {
        $made = $this->globalAdminKey();
        $person = $this->people->withSignIn();
        $grant = $this->heldBy($person);
        $headers = $this->headersOf($made);

        $this->callOperation('PATCH', $this->holdingPath($person->public_id, $grant), ['endsAt' => now()->addWeek()->utc()->format('Y-m-d\TH:i:s\Z')], $this->withTagOf('/api/v1/people/'.$person->public_id, $headers))->assertStatus(200);
        $this->assertActorIsTheKey($grant->public_id, $made);
        $this->callOperation('DELETE', $this->holdingPath($person->public_id, $grant), headers: $headers)->assertStatus(204);

        $this->assertNotNull($this->stored(RoleGrant::class)->whereKey($grant->id)->sole()->ends_at);
        $this->assertActorIsTheKey($grant->public_id, $made);
    }

    public function test_a_key_never_gives_changes_or_ends_its_makers_holding_nor_raises_a_role_its_maker_holds(): void
    {
        $made = $this->globalAdminKey();
        $maker = $this->makerOf($made);
        $headers = $this->headersOf($made);
        $role = $this->plainRole();
        $makersGrant = $this->heldBy($maker, $role);

        $this->giveThrough($maker->public_id, $this->plainRole(), $headers)->assertStatus(422)->assertJsonPath('error.code', 'ownRoles');
        $this->callOperation('PATCH', $this->holdingPath($maker->public_id, $makersGrant), ['endsAt' => now()->addWeek()->utc()->format('Y-m-d\TH:i:s\Z')], $this->withTagOf('/api/v1/people/'.$maker->public_id, $headers))->assertJsonPath('error.code', 'ownRoles');
        $this->callOperation('DELETE', $this->holdingPath($maker->public_id, $makersGrant), headers: $headers)->assertJsonPath('error.code', 'ownRoles');
        $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, ['levels' => [...self::NO_LEVELS, 'events' => 'manage']], $this->withTagOf('/api/v1/roles/'.$role->public_id, $headers))->assertJsonPath('error.code', 'ownRoles');

        $this->assertNull($this->stored(RoleGrant::class)->whereKey($makersGrant->id)->sole()->ends_at, 'The maker\'s holding stands.');
        $this->assertSame(0, $this->stored(RoleGrant::class)->where('person_id', $maker->id)->where('given_by_integration_key_id', $made->key->id)->count());
        $this->giveThrough($this->people->withSignIn()->public_id, $this->plainRole(), $headers)->assertStatus(201);
    }

    public function test_a_key_that_no_longer_holds_the_global_admin_permission_by_the_lock_is_refused(): void
    {
        $made = $this->globalAdminKey();
        $person = $this->people->withSignIn();
        $role = $this->plainRole();
        $this->app->make(IntegrationKeyService::class)->revoke($made->key);
        $by = ActedBy::key($made->key);

        $refusals = $this->asSomeone(fn (): array => [
            $this->app->make(RoleGrantService::class)->give($person, $role, null, $by),
            $this->app->make(RoleService::class)->createAs(new RoleDefinition('Late '.bin2hex(random_bytes(3)), AreaLevels::everywhere(Level::None), []), $by),
            $this->app->make(RoleService::class)->retire($role, $by),
        ]);

        foreach ($refusals as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame('permissionMissing', $refused->code->value);
        }
        $this->assertSame(0, $this->stored(RoleGrant::class)->where('person_id', $person->id)->count());
        $this->assertNull($this->stored(Role::class)->whereKey($role->id)->sole()->retired_at);
    }

    public function test_a_key_without_the_global_admin_permission_is_refused_and_gives_nothing(): void
    {
        $made = $this->key([Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->withSignIn();

        $this->giveThrough($person->public_id, $this->plainRole(), $this->headersOf($made))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/roles', ['name' => 'Refused', 'levels' => self::NO_LEVELS, 'permissionsApart' => []], $this->headersOf($made))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(RoleGrant::class)->where('person_id', $person->id)->count());
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_name_the_person(): void
    {
        $role = $this->plainRole();
        [$admin, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        [$owner, $token] = $this->withPersonalToken([Permission::SystemGlobalAdmin]);
        [$beside, $besideHeaders] = $this->besideFrontendKey([Permission::SystemGlobalAdmin]);

        $byPerson = $this->giveThrough($this->people->withSignIn()->public_id, $role, $as)->assertStatus(201);
        $byToken = $this->giveThrough($this->people->withSignIn()->public_id, $role, $token)->assertStatus(201);
        $byFrontend = $this->giveThrough($this->people->withSignIn()->public_id, $role, $besideHeaders)->assertStatus(201);

        $this->assertSame([$admin->id, null], $this->giversOf((string) $byPerson->json('id')));
        $this->assertSame([$owner->id, null], $this->giversOf((string) $byToken->json('id')));
        $this->assertSame([$beside->id, null], $this->giversOf((string) $byFrontend->json('id')));
    }

    public function test_while_the_column_is_pending_a_keys_grant_is_refused_and_a_persons_is_taken(): void
    {
        $made = $this->globalAdminKey();
        $role = $this->plainRole();
        [$admin, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $person = $this->people->withSignIn();
        $other = $this->people->withSignIn();

        $this->whileColumnIsPending('role_grants', 'given_by_integration_key_id', [RoleService::class, RoleGrantService::class], function () use ($made, $role, $as, $admin, $person, $other): void {
            $this->assertUnavailable($this->giveThrough($person->public_id, $role, $this->headersOf($made)));
            $given = $this->giveThrough($other->public_id, $role, $as)->assertStatus(201);

            $this->assertSame(0, $this->stored(RoleGrant::class)->where('person_id', $person->id)->count());
            $this->assertSame($admin->id, $this->stored(RoleGrant::class)->where('public_id', $given->json('id'))->sole()->given_by_person_id);
        });
    }

    /**
     * A key given the global admin permission.
     */
    private function globalAdminKey(): MadeKey
    {
        return $this->key([Permission::SystemGlobalAdmin]);
    }

    /**
     * The headers of a key's call.
     *
     * @param  MadeKey  $made  The key.
     * @return array<string, string>
     */
    private function headersOf(MadeKey $made): array
    {
        return ['MH-Integration-Key' => $made->text->text()];
    }

    /**
     * A role that gives viewing events alone, made by nobody.
     */
    private function plainRole(): Role
    {
        return $this->asSomeone(fn (): Role => $this->app->make(RoleService::class)->create(new RoleDefinition('Plain '.bin2hex(random_bytes(4)), new AreaLevels([...array_map(static fn (): Level => Level::None, self::NO_LEVELS), 'events' => Level::View]), [])));
    }

    /**
     * A holding of a role given to a person by nobody.
     *
     * @param  Person  $person  The person.
     * @param  ?Role  $role  The role; a new plain one when null.
     */
    private function heldBy(Person $person, ?Role $role = null): RoleGrant
    {
        $role ??= $this->plainRole();
        $grant = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system()));
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return $grant;
    }

    /**
     * Give a role through the API.
     *
     * @param  string  $personId  The person's public id.
     * @param  Role  $role  The role.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function giveThrough(string $personId, Role $role, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$personId.'/givenRoles', ['roleId' => $role->public_id], $headers);
    }

    /**
     * The path of a person's holding.
     *
     * @param  string  $personId  The person's public id.
     * @param  RoleGrant  $grant  The holding.
     */
    private function holdingPath(string $personId, RoleGrant $grant): string
    {
        return '/api/v1/people/'.$personId.'/givenRoles/'.$grant->public_id;
    }

    /**
     * The holdings of a role as a reader is given them, by their holder's id.
     *
     * @param  Role  $role  The role.
     * @param  array<string, string>  $headers  The reader's headers.
     * @return array<string, array<string, mixed>>
     */
    private function holdingsOf(Role $role, array $headers): array
    {
        $items = (array) $this->callOperation('GET', '/api/v1/givenRoles?roleId='.$role->public_id, headers: $headers)->assertStatus(200)->json('items');
        $byHolder = [];
        foreach ($items as $item) {
            $this->assertIsArray($item);
            $byHolder[(string) $item['person']['id']] = $item;
        }

        return $byHolder;
    }

    /**
     * Who a holding records as having given it: the person and the key.
     *
     * @param  string  $grantId  The holding's public id.
     * @return array{0: ?int, 1: ?int}
     */
    private function giversOf(string $grantId): array
    {
        $grant = $this->stored(RoleGrant::class)->where('public_id', $grantId)->sole();

        return [$grant->given_by_person_id, $grant->given_by_integration_key_id];
    }

    /**
     * Run some work as a person acting, as the services ask of the caller.
     *
     * @template T
     *
     * @param  \Closure(): T  $work  The work.
     * @return T
     */
    private function asSomeone(\Closure $work): mixed
    {
        return $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction($work));
    }
}
