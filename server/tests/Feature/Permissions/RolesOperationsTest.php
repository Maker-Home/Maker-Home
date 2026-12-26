<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\Database\CountsStatements;

/**
 * The operations on the catalogue and the roles: listPermissions, listPermissionHolders, listRoles, createRole,
 * readRole, changeRole and retireRole, through the whole API layer and the real permission function (PRM-1, PRM-3,
 * PRM-7, PRM-8).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
 */
final class RolesOperationsTest extends PermissionsTestCase
{
    use CountsStatements;

    public function test_list_permissions_answers_every_row_of_the_catalogue_to_a_holder_of_the_permission(): void
    {
        $as = $this->signedIn($this->admin());

        // The catalogue caps the list, so its largest page holds it whole, and a page larger than the catalogue is brought down to it.
        $page = $this->callOperation('GET', '/api/v1/permissions?limit='.count(Permission::cases()), headers: $as)->assertStatus(200);
        $items = (array) $page->json('items');
        $this->assertSame(array_column($items, 'key'), array_column((array) $this->callOperation('GET', '/api/v1/permissions?limit='.(count(Permission::cases()) + 1), headers: $as)->assertStatus(200)->json('items'), 'key'), 'A page larger than the catalogue is the catalogue.');

        $this->assertNull($page->json('nextCursor'), 'One page holds the catalogue.');
        $this->assertSame(array_map(static fn (Permission $permission): string => $permission->value, Permission::cases()), array_column($items, 'key'));
        $globalAdmin = (array) $items[array_search(Permission::SystemGlobalAdmin, Permission::cases(), true)];
        $this->assertSame(['system.globalAdmin', 'system'], [$globalAdmin['key'], $globalAdmin['area']]);
        $this->assertStringContainsString('giving, changing and ending a person\'s role', (string) $globalAdmin['meaning'], 'The meaning uses the words the buttons say.');
        $mine = (array) $items[array_search(Permission::MembersPersonMineView, Permission::cases(), true)];
        $this->assertContains('own', array_column((array) $mine['builtInFor'], 'name'), 'A mine permission names whom it is built in for.');
        $this->assertContains('guardian', $mine['relationshipsUnder18'], 'The catalogue says which relationships hold only under 18.');
        $first = $this->callOperation('GET', '/api/v1/permissions?limit=20', headers: $as)->assertStatus(200);
        $this->assertCount(20, (array) $first->json('items'));
        $second = $this->callOperation('GET', '/api/v1/permissions?limit=20&cursor='.$first->json('nextCursor'), headers: $as)->assertStatus(200);
        $this->assertSame(Permission::cases()[20]->value, $second->json('items.0.key'));
    }

    public function test_a_list_that_names_no_record_is_refused_to_a_person_who_reaches_only_their_own(): void
    {
        $as = $this->signedIn($this->person());

        foreach (['/api/v1/permissions', '/api/v1/roles', '/api/v1/roleGrants'] as $path) {
            $this->callOperation('GET', $path, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
    }

    #[Group('slow')]
    public function test_list_permission_holders_names_each_holder_with_the_roles_that_give_it(): void
    {
        $as = $this->signedIn($this->admin());
        $holder = $this->person();
        $viewing = $this->role([Permission::MembersPersonListView]);
        $editing = $this->role([Permission::MembersPersonListView, Permission::MembersPersonEdit]);
        $this->grantRoleTo($holder, $viewing);
        $this->grantRoleTo($holder, $editing);
        $this->grantRoleTo($this->person(), $this->role(self::everyPermissionOf([Area::Events])));

        // Every page: every system admin other tests left holds the permission too.
        $items = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/permissions/members.personList.view/holders?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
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
        $role = $this->role([Permission::EventsSessionView, Permission::EventsSessionEdit, Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]);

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
        $this->assertEqualsCanonicalizing(['events.session.view', 'events.session.edit', 'members.person.suspend', 'members.person.reinstate'], $found[0]['permissions']);
        $page = $this->callOperation('GET', '/api/v1/roles?limit=1', headers: $as)->assertStatus(200);
        $this->assertCount(1, (array) $page->json('items'));
        $this->assertIsString($page->json('nextCursor'));
    }

    public function test_create_role_makes_a_role_audited_as_the_caller_s(): void
    {
        $admin = $this->admin();
        $as = $this->signedIn($admin);

        $response = $this->callOperation('POST', '/api/v1/roles', ['name' => 'Helpers', 'permissions' => ['events.session.view', 'members.person.suspend', 'members.person.reinstate']], $as);

        $response->assertStatus(201)->assertJsonPath('name', 'Helpers');
        $this->assertEqualsCanonicalizing(['events.session.view', 'members.person.suspend', 'members.person.reinstate'], $response->json('permissions'));
        $this->assertSame(['id', 'etag', 'name', 'permissions', 'needsCertifications', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $entry = DB::table('audit_entries')->where('record_type', 'role')->where('record_public_id', $response->json('id'))->first();
        $this->assertNotNull($entry);
        $this->assertSame($admin->public_id, $entry->actor_person_id);
        $this->assertSame('createRole', $entry->operation_id);
        $asked = end($this->reauthentications->asked);
        $this->assertIsArray($asked);
        $this->assertSame('createRole', $asked[1], 'A reauthentication was asked for this operation.');
    }

    public function test_create_role_refuses_a_mine_permission_an_unknown_permission_an_undeclared_field_and_a_missing_reauthentication(): void
    {
        $as = $this->signedIn($this->admin());
        $before = DB::table('roles')->count();

        $this->callOperation('POST', '/api/v1/roles', ['name' => 'Bad', 'permissions' => ['members.person.mine.view', 'members.personList.view']], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['permissions.0']]]);
        $this->callOperation('POST', '/api/v1/roles', ['name' => 'Bad', 'permissions' => [], 'colour' => 'red'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['colour']]]);
        $this->callOperation('POST', '/api/v1/roles', ['name' => 'Bad'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['permissions']]]);
        $this->callOperation('POST', '/api/v1/roles', ['name' => 'Bad', 'permissions' => ['events.session.work']], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['permissions.0']]]);
        $this->reauthentications->given = false;
        $this->callOperation('POST', '/api/v1/roles', ['name' => 'Bad', 'permissions' => []], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame($before, DB::table('roles')->count());
    }

    public function test_only_a_holder_of_the_global_admin_permission_creates_changes_or_retires_a_role(): void
    {
        $viewer = $this->person();
        $this->grantRoleTo($viewer, $this->role(self::everyPermissionOf([Area::System, Area::Members])));
        $as = $this->signedIn($viewer);
        $role = $this->role();
        $body = ['name' => 'Nope', 'permissions' => []];

        $this->callOperation('POST', '/api/v1/roles', $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, ['name' => 'Nope'], $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', '/api/v1/roles/'.$role->public_id, headers: $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/roles/'.$role->public_id, headers: $as)->assertStatus(200);
        $this->callOperation('POST', '/api/v1/roles', $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_read_role_answers_a_role_in_use_and_not_found_for_any_other(): void
    {
        $as = $this->signedIn($this->admin());
        $role = $this->role([Permission::EventsSessionView]);
        $retired = $this->role();
        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->app->make(RoleService::class)->retire($retired, ActedBy::system())));

        $this->callOperation('GET', '/api/v1/roles/'.$role->public_id, headers: $as)->assertStatus(200)->assertJsonPath('permissions', ['events.session.view']);
        $retiredAnswer = $this->callOperation('GET', '/api/v1/roles/'.$retired->public_id, headers: $as)->assertStatus(404);
        $missing = $this->callOperation('GET', '/api/v1/roles/'.$this->ids->next()->value, headers: $as)->assertStatus(404);
        $this->assertSame($missing->getContent(), $retiredAnswer->getContent());
        $this->callOperation('GET', '/api/v1/roles/'.$role->public_id.'?full=1', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['full']]]);
    }

    public function test_change_role_changes_only_what_is_sent_and_takes_effect_for_its_holders(): void
    {
        $as = $this->signedIn($this->admin());
        $role = $this->role([Permission::EventsSessionView]);
        $holder = $this->person();
        $this->grantRoleTo($holder, $role);
        $holderAs = $this->signedIn($holder);
        $this->callOperation('GET', '/api/v1/roles', headers: $holderAs)->assertStatus(403);

        $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, ['permissions' => ['system.role.view']], $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))
            ->assertStatus(200)->assertJsonPath('name', $role->name)->assertJsonPath('permissions', ['system.role.view']);
        $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, ['name' => 'Renamed '.$this->ids->next()->value], $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))
            ->assertStatus(200)->assertJsonPath('permissions', ['system.role.view']);

        $this->callOperation('GET', '/api/v1/roles', headers: $holderAs)->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, [], $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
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

            $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, ['permissions' => []], $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))
                ->assertStatus(409)->assertJsonPath('error.code', 'lastSystemAdmin');
        });
    }

    public function test_retire_role_retires_a_role_nobody_holds_and_refuses_one_still_held(): void
    {
        $as = $this->signedIn($this->admin());
        $held = $this->role();
        $this->grantRoleTo($this->person(), $held);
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

        foreach (['/api/v1/permissions?sort=key', '/api/v1/permissions/members.personList.view/holders?sort=name', '/api/v1/roles?sort=name'] as $uri) {
            $this->callOperation('GET', $uri, headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
        }
    }

    public function test_change_role_refuses_a_raise_of_a_role_the_caller_holds_and_lets_them_lower_it(): void
    {
        $admin = $this->admin();
        $as = $this->signedIn($admin);
        $kept = ['events.session.view', 'events.session.edit', 'members.person.suspend', 'members.person.reinstate'];
        $held = $this->role([Permission::EventsSessionView, Permission::EventsSessionEdit, Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]);
        $this->grantRoleTo($admin, $held);
        $path = '/api/v1/roles/'.$held->public_id;

        $this->callOperation('PATCH', $path, ['permissions' => [...$kept, 'events.session.cancel']], $this->withTagOf($path, $as))->assertStatus(422)->assertJsonPath('error.code', 'ownRoles');
        $this->callOperation('PATCH', $path, ['permissions' => ['members.person.suspend', 'members.person.reinstate', 'reports.reportRun.exportPersonalData']], $this->withTagOf($path, $as))->assertStatus(422)->assertJsonPath('error.code', 'ownRoles');
        $this->assertEqualsCanonicalizing($kept, DB::table('role_permissions')->where('role_id', $held->id)->pluck('permission')->all());

        $this->callOperation('PATCH', $path, ['permissions' => ['events.session.view']], $this->withTagOf($path, $as))
            ->assertStatus(200)->assertJsonPath('permissions', ['events.session.view']);
        $raised = $this->callOperation('PATCH', $path, ['permissions' => ['events.session.view', 'events.session.cancel']], $this->withTagOf($path, $this->signedIn($this->admin())))->assertStatus(200);
        $this->assertEqualsCanonicalizing(['events.session.view', 'events.session.cancel'], $raised->json('permissions'), 'Another system admin raises it.');
    }

    public function test_change_role_of_its_permissions_alone_moves_when_it_was_changed(): void
    {
        $as = $this->signedIn($this->admin());
        $role = $this->role([Permission::EventsSessionView]);
        $before = $this->callOperation('GET', '/api/v1/roles/'.$role->public_id, headers: $as)->assertStatus(200)->json('updatedAt');
        $this->travelTo(CarbonImmutable::now()->addMinutes(5));

        $after = $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, ['permissions' => ['events.session.view', 'members.person.suspend', 'members.person.reinstate']], $this->withTagOf('/api/v1/roles/'.$role->public_id, $as))->assertStatus(200)->json('updatedAt');

        $this->assertIsString($before);
        $this->assertIsString($after);
        $this->assertGreaterThan(CarbonImmutable::parse($before), CarbonImmutable::parse($after));
        $this->assertSame(['created'], DB::table('audit_entries')->where('record_type', 'role')->where('record_public_id', $role->public_id)->orderBy('sequence')->pluck('action')->all(), 'The role\'s own fields did not change; its permissions\' rows carry the change.');
    }

    public function test_a_person_with_no_role_is_refused_a_role_and_a_permission_s_holders(): void
    {
        $as = $this->signedIn($this->person());
        $role = $this->role([Permission::EventsSessionView]);

        $role = $this->callOperation('GET', '/api/v1/roles/'.$role->public_id, headers: $as)->assertStatus(403);
        $missing = $this->callOperation('GET', '/api/v1/roles/'.$this->ids->next()->value, headers: $as)->assertStatus(403);
        $this->assertSame($missing->getContent(), $role->getContent());
        $holders = $this->callOperation('GET', '/api/v1/permissions/members.personList.view/holders', headers: $as)->assertStatus(403);
        $unknown = $this->callOperation('GET', '/api/v1/permissions/members.person.nothing/holders', headers: $as)->assertStatus(403);
        $this->assertSame($unknown->getContent(), $holders->getContent());
    }

    public function test_a_page_of_four_holders_of_a_permission_costs_the_statements_of_one(): void
    {
        $as = $this->signedIn($this->admin());
        $permission = Permission::CertificationsCertificationDocumentCreate;
        $first = $this->person();
        $this->grantRoleTo($first, $this->role([$permission]));
        // The holders are by person, and the page starts at the test's first, whatever holders earlier tests left.
        $path = $this->pageFrom('/api/v1/permissions/'.$permission->value.'/holders?', $first->public_id, $as, 'person.id');
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', $path.'limit='.$limit, headers: $as)->assertStatus(200);
        $page(1)()->assertJsonPath('items.0.person.id', $first->public_id);
        $one = $this->statementCount($page(1));
        foreach (range(1, 3) as $more) {
            $this->grantRoleTo($this->person(), $this->role([$permission]));
        }

        $page(4)()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page(4)), 'Four holders, each by a role of its own, cost what one does.');
    }

    public function test_a_page_of_four_roles_costs_the_statements_of_one(): void
    {
        $as = $this->signedIn($this->admin());
        $first = $this->role([Permission::CertificationsCertificationView]);
        $this->grantRoleTo($this->person(), $first);
        // The roles are oldest first, and the page starts at the test's first, whatever roles earlier tests left.
        $path = $this->pageFrom('/api/v1/roles?', $first->public_id, $as);
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', $path.'limit='.$limit, headers: $as)->assertStatus(200);
        $page(1)()->assertJsonPath('items.0.id', $first->public_id);
        $one = $this->statementCount($page(1));
        foreach ([Permission::EventsProgramView, Permission::MembersPersonListView, Permission::AccessToolView] as $permission) {
            $this->grantRoleTo($this->person(), $this->role([$permission]));
        }

        $page(4)()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page(4)), 'Four roles, each with a permission and a holder of its own, cost what one does.');
    }
}
