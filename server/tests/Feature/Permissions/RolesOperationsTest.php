<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * The operations on the catalogue and the roles (docs/design.md PRM-1, PRM-3, PRM-7, PRM-8):
 * listPermissions, listPermissionHolders, listRoles, createRole, readRole, changeRole and retireRole,
 * each through the whole API layer and the real permission function.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RolesOperationsTest extends PermissionsTestCase
{
    /** Every area at none, as a body sends it. */
    private const array NO_LEVELS = ['members' => 'none', 'money' => 'none', 'events' => 'none', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'];

    public function test_list_permissions_answers_every_row_of_the_catalogue_to_a_holder_of_the_permission(): void
    {
        $as = $this->signedIn($this->admin());

        // The catalogue is longer than the longest page, so it is read as a client reads it: page after page.
        $items = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/permissions?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            $items = [...$items, ...(array) $page->json('items')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor) && count($items) <= count(Permission::cases()));

        $this->assertNull($cursor, 'The last page names no next.');
        $this->assertSame(array_map(static fn (Permission $permission): string => $permission->value, Permission::cases()), array_column($items, 'key'));
        $this->assertSame(['key' => 'system.globalAdmin', 'area' => 'system', 'level' => 'apart', 'relationships' => [], 'relationshipsUnder18' => [], 'readsPersonalData' => false],
            ApiTestCase::withoutTags(array_diff_key((array) $items[array_search(Permission::SystemGlobalAdmin, Permission::cases(), true)], ['meaning' => true])));
        $this->assertSame('The global admin permission. Give, change or end a person\'s role, and create, change or delete a role and what it may do.',
            $items[array_search(Permission::SystemGlobalAdmin, Permission::cases(), true)]['meaning'], 'The meaning uses the word the button says.');
        $this->assertSame(['own', 'payer', 'householdAdult', 'guardian', 'student'], $items[1]['relationships']);
        $this->assertSame(['guardian'], $items[1]['relationshipsUnder18'], 'The catalogue says which relationships hold only under 18.');
        $first = $this->callOperation('GET', '/api/v1/permissions?limit=20', headers: $as)->assertStatus(200);
        $this->assertCount(20, (array) $first->json('items'));
        $second = $this->callOperation('GET', '/api/v1/permissions?limit=20&cursor='.$first->json('nextCursor'), headers: $as)->assertStatus(200);
        $this->assertSame(Permission::cases()[20]->value, $second->json('items.0.key'));
    }

    public function test_a_list_that_names_no_record_is_refused_to_a_person_who_reaches_only_their_own(): void
    {
        $as = $this->signedIn($this->person());

        foreach (['/api/v1/permissions', '/api/v1/roles', '/api/v1/givenRoles'] as $path) {
            $this->callOperation('GET', $path, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
    }

    #[Group('slow')]
    public function test_list_permission_holders_names_each_holder_with_the_roles_that_give_it(): void
    {
        $as = $this->signedIn($this->admin());
        $holder = $this->person();
        $viewing = $this->role(['members' => 'view']);
        $editing = $this->role(['members' => 'edit']);
        $this->give($holder, $viewing);
        $this->give($holder, $editing);
        $this->give($this->person(), $this->role(['events' => 'manage']));

        // Every page: every system admin other tests left holds the permission too.
        $items = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/permissions/members.person.list/holders?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $items = [...$items, ...(array) $page->json('items')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        $mine = array_values(array_filter($items, static fn (array $item): bool => $item['person']['id'] === $holder->public_id));
        $this->assertCount(1, $mine);
        $this->assertSame(['id' => $holder->public_id, 'name' => $holder->display_name], ApiTestCase::withoutTags($mine[0]['person']));
        $this->assertSame([$viewing->public_id, $editing->public_id], array_column($mine[0]['roles'], 'id'));
        $this->callOperation('GET', '/api/v1/permissions/members.person.nothing/holders', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_list_roles_pages_the_roles_in_use(): void
    {
        $as = $this->signedIn($this->admin());
        $role = $this->role(['events' => 'edit'], [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]);

        // Other classes leave roles behind, so the list is read to its end.
        $all = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/roles?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $all = [...$all, ...(array) $page->json('items')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));
        $found = array_values(array_filter($all, static fn (array $item): bool => $item['id'] === $role->public_id));

        $this->assertCount(1, $found);
        $this->assertSame([...self::NO_LEVELS, 'events' => 'edit'], ApiTestCase::withoutTags($found[0]['levels']));
        $this->assertSame(['members.person.suspend', 'members.person.reinstate'], $found[0]['permissionsApart']);
        $page = $this->callOperation('GET', '/api/v1/roles?limit=1', headers: $as)->assertStatus(200);
        $this->assertCount(1, (array) $page->json('items'));
        $this->assertIsString($page->json('nextCursor'));
    }

    public function test_create_role_makes_a_role_audited_as_the_caller_s(): void
    {
        $admin = $this->admin();
        $as = $this->signedIn($admin);

        $response = $this->callOperation('POST', '/api/v1/roles', ['name' => 'Helpers', 'levels' => [...self::NO_LEVELS, 'events' => 'view'], 'permissionsApart' => ['members.person.suspend', 'members.person.reinstate', 'members.person.suspend']], $as);

        $response->assertStatus(201)->assertJsonPath('name', 'Helpers')->assertJsonPath('levels.events', 'view')->assertJsonPath('permissionsApart', ['members.person.suspend', 'members.person.reinstate']);
        $this->assertSame(['id', 'etag', 'name', 'levels', 'permissionsApart', 'needsCertifications', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $entry = DB::table('audit_entries')->where('record_type', 'role')->where('record_public_id', $response->json('id'))->first();
        $this->assertNotNull($entry);
        $this->assertSame($admin->public_id, $entry->actor_person_id);
        $this->assertSame('createRole', $entry->operation_id);
        $asked = end($this->reauthentications->asked);
        $this->assertIsArray($asked);
        $this->assertSame('createRole', $asked[1], 'A reauthentication was asked for this operation.');
    }

    public function test_create_role_refuses_a_permission_at_a_level_an_unknown_level_an_undeclared_field_and_a_missing_reauthentication(): void
    {
        $as = $this->signedIn($this->admin());
        $before = DB::table('roles')->count();

        $this->callOperation('POST', '/api/v1/roles', ['name' => 'Bad', 'levels' => self::NO_LEVELS, 'permissionsApart' => ['members.person.identify', 'members.personList.view']], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['permissionsApart.0']]]);
        $this->callOperation('POST', '/api/v1/roles', ['name' => 'Bad', 'levels' => self::NO_LEVELS, 'permissionsApart' => [], 'colour' => 'red'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['colour']]]);
        $this->callOperation('POST', '/api/v1/roles', ['name' => 'Bad', 'levels' => ['members' => 'view'], 'permissionsApart' => []], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['levels.money']]]);
        $this->callOperation('POST', '/api/v1/roles', ['name' => 'Bad', 'levels' => [...self::NO_LEVELS, 'events' => 'work'], 'permissionsApart' => []], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['levels.events']]]);
        $this->reauthentications->given = false;
        $this->callOperation('POST', '/api/v1/roles', ['name' => 'Bad', 'levels' => self::NO_LEVELS, 'permissionsApart' => []], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame($before, DB::table('roles')->count());
    }

    public function test_only_a_holder_of_the_global_admin_permission_creates_changes_or_retires_a_role(): void
    {
        $viewer = $this->person();
        $this->give($viewer, $this->role(['system' => 'manage', 'members' => 'manage']));
        $as = $this->signedIn($viewer);
        $role = $this->role();
        $body = ['name' => 'Nope', 'levels' => self::NO_LEVELS, 'permissionsApart' => []];

        $this->callOperation('POST', '/api/v1/roles', $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, ['name' => 'Nope'], $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', '/api/v1/roles/'.$role->public_id, headers: $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/roles/'.$role->public_id, headers: $as)->assertStatus(200);
        $this->callOperation('POST', '/api/v1/roles', $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_read_role_answers_a_role_in_use_and_not_found_for_any_other(): void
    {
        $as = $this->signedIn($this->admin());
        $role = $this->role(['reports' => 'view']);
        $retired = $this->role();
        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->app->make(RoleService::class)->retire($retired, ActedBy::system())));

        $this->callOperation('GET', '/api/v1/roles/'.$role->public_id, headers: $as)->assertStatus(200)->assertJsonPath('levels.reports', 'view');
        $retiredAnswer = $this->callOperation('GET', '/api/v1/roles/'.$retired->public_id, headers: $as)->assertStatus(404);
        $missing = $this->callOperation('GET', '/api/v1/roles/'.$this->ids->next()->value, headers: $as)->assertStatus(404);
        $this->assertSame($missing->getContent(), $retiredAnswer->getContent());
        $this->callOperation('GET', '/api/v1/roles/'.$role->public_id.'?full=1', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['full']]]);
    }

    public function test_change_role_changes_only_what_is_sent_and_takes_effect_for_its_holders(): void
    {
        $as = $this->signedIn($this->admin());
        $role = $this->role(['events' => 'view']);
        $holder = $this->person();
        $this->give($holder, $role);
        $holderAs = $this->signedIn($holder);
        $this->callOperation('GET', '/api/v1/roles', headers: $holderAs)->assertStatus(403);

        $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, ['levels' => [...self::NO_LEVELS, 'system' => 'view']], $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))
            ->assertStatus(200)->assertJsonPath('name', $role->name)->assertJsonPath('levels.system', 'view')->assertJsonPath('levels.events', 'none');
        $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, ['permissionsApart' => ['reports.reportRun.exportPersonalData']], $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))
            ->assertStatus(200)->assertJsonPath('permissionsApart', ['reports.reportRun.exportPersonalData'])->assertJsonPath('levels.system', 'view');

        $this->callOperation('GET', '/api/v1/roles', headers: $holderAs)->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, [], $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, ['name' => 'X', 'type' => 'y'], $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
        $this->callOperation('PATCH', '/api/v1/roles/'.$this->ids->next()->value, ['name' => 'X'], $as)->assertStatus(404);
    }

    #[Group('slow')]
    public function test_change_role_refuses_to_take_the_global_admin_permission_from_the_last_system_admin(): void
    {
        $admin = $this->admin();
        $as = $this->signedIn($admin);
        $this->withOnlyAdmin($admin, function () use ($as): void {
            $role = $this->app->make(RoleService::class)->firstCarrying(Permission::SystemGlobalAdmin);
            $this->assertInstanceOf(Role::class, $role);

            $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, ['permissionsApart' => []], $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))
                ->assertStatus(409)->assertJsonPath('error.code', 'lastSystemAdmin');
        });
    }

    public function test_retire_role_retires_a_role_nobody_holds_and_refuses_one_still_held(): void
    {
        $as = $this->signedIn($this->admin());
        $held = $this->role();
        $this->give($this->person(), $held);
        $free = $this->role();

        $this->callOperation('DELETE', '/api/v1/roles/'.$held->public_id, headers: $this->withTagOf('/api/v1/roles/'.$held->public_id, $as))->assertStatus(409)->assertJsonPath('error.code', 'roleStillHeld');
        $this->callOperation('DELETE', '/api/v1/roles/'.$free->public_id, headers: $this->withTagOf('/api/v1/roles/'.$free->public_id, $as))->assertStatus(204)->assertContent('');
        $this->callOperation('DELETE', '/api/v1/roles/'.$free->public_id, headers: $this->withTagOf('/api/v1/roles/'.$free->public_id, $as))->assertStatus(404);
        $this->callOperation('DELETE', '/api/v1/roles/'.$held->public_id.'?force=1', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['force']]]);
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_type', 'role')->where('record_public_id', $free->public_id)->orderBy('sequence')->pluck('action')->all());
    }

    public function test_undeclared_fields_are_refused_by_the_lists(): void
    {
        $as = $this->signedIn($this->admin());

        foreach (['/api/v1/permissions?sort=key', '/api/v1/permissions/members.person.list/holders?sort=name', '/api/v1/roles?sort=name'] as $uri) {
            $this->callOperation('GET', $uri, headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
        }
    }

    public function test_change_role_refuses_a_raise_of_a_role_the_caller_holds_and_lets_them_lower_it(): void
    {
        $admin = $this->admin();
        $as = $this->signedIn($admin);
        $held = $this->role(['events' => 'edit'], [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]);
        $this->give($admin, $held);
        $systemAdmin = $this->app->make(RoleService::class)->firstCarrying(Permission::SystemGlobalAdmin);
        $this->assertInstanceOf(Role::class, $systemAdmin);
        $path = '/api/v1/roles/'.$held->public_id;

        $carried = array_map(static fn (Permission $permission): string => $permission->value, $this->app->make(RoleHoldings::class)->apartOf([$systemAdmin])[$systemAdmin->id] ?? []);
        $this->callOperation('PATCH', '/api/v1/roles/'.$systemAdmin->public_id, ['permissionsApart' => [...$carried, 'members.person.suspend', 'members.person.reinstate']], $this->withTagOf('/api/v1/roles/'.$systemAdmin->public_id, $as))
            ->assertStatus(422)->assertJsonPath('error.code', 'ownRoles');
        $this->callOperation('PATCH', $path, ['levels' => [...self::NO_LEVELS, 'events' => 'manage']], $this->withTagOf($path, $as))->assertStatus(422)->assertJsonPath('error.code', 'ownRoles');
        $this->callOperation('PATCH', $path, ['permissionsApart' => ['members.person.suspend', 'members.person.reinstate', 'reports.reportRun.exportPersonalData']], $this->withTagOf($path, $as))->assertStatus(422)->assertJsonPath('error.code', 'ownRoles');
        $this->assertNotContains('members.person.suspend', DB::table('role_permissions_apart')->where('role_id', $systemAdmin->id)->pluck('permission')->all());
        $this->assertSame('edit', $held->fresh()?->events_level);

        $this->callOperation('PATCH', $path, ['levels' => [...self::NO_LEVELS, 'events' => 'view'], 'permissionsApart' => []], $this->withTagOf($path, $as))
            ->assertStatus(200)->assertJsonPath('levels.events', 'view')->assertJsonPath('permissionsApart', []);
        $this->callOperation('PATCH', $path, ['levels' => [...self::NO_LEVELS, 'events' => 'manage']], $this->withTagOf($path, $this->signedIn($this->admin())))
            ->assertStatus(200)->assertJsonPath('levels.events', 'manage');
    }

    public function test_change_role_of_its_permissions_apart_alone_moves_when_it_was_changed(): void
    {
        $as = $this->signedIn($this->admin());
        $role = $this->role(['events' => 'view']);
        $before = $this->callOperation('GET', '/api/v1/roles/'.$role->public_id, headers: $as)->assertStatus(200)->json('updatedAt');
        $this->travelTo(CarbonImmutable::now()->addMinutes(5));

        $after = $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, ['permissionsApart' => ['members.person.suspend', 'members.person.reinstate']], $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))->assertStatus(200)->json('updatedAt');

        $this->assertIsString($before);
        $this->assertIsString($after);
        $this->assertGreaterThan(CarbonImmutable::parse($before), CarbonImmutable::parse($after));
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_type', 'role')->where('record_public_id', $role->public_id)->orderBy('sequence')->pluck('action')->all());
    }

    public function test_a_person_with_no_role_is_answered_not_found_for_a_role_and_a_permission_s_holders(): void
    {
        $as = $this->signedIn($this->person());
        $role = $this->role(['events' => 'view']);

        $role = $this->callOperation('GET', '/api/v1/roles/'.$role->public_id, headers: $as)->assertStatus(404);
        $missing = $this->callOperation('GET', '/api/v1/roles/'.$this->ids->next()->value, headers: $as)->assertStatus(404);
        $this->assertSame($missing->getContent(), $role->getContent());
        $holders = $this->callOperation('GET', '/api/v1/permissions/members.person.list/holders', headers: $as)->assertStatus(404);
        $unknown = $this->callOperation('GET', '/api/v1/permissions/members.person.nothing/holders', headers: $as)->assertStatus(404);
        $this->assertSame($unknown->getContent(), $holders->getContent());
    }
}
