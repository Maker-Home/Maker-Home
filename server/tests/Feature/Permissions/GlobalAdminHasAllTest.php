<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\StatusPermissions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Permissions\RolePermission;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Services\Permissions\GrantsMemo;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Permissions\GrantedPermissions;
use App\Support\Permissions\PermissionHolderGrants;
use App\Support\Refusal;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Permissions\SwitchedRolePowers;

/**
 * A person who holds the global admin permission passes every permission check (docs/design.md D295,
 * PRM-7, PRM-8, PRM-12, PRM-14, SEC-21, SEC-59): every permission a role can give, at every record,
 * through a role that carries that permission and no other, and the reads of who may do what say
 * so. The limits that are not permissions still hold: the second factor a role's powers need, a token's
 * scope, a reauthentication, that nobody gives themselves a role, and that a key is never given a
 * permission for one's own records. A permission no role gives, reached only through a relationship to the
 * record, is not given by this one either.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class GlobalAdminHasAllTest extends PermissionsTestCase
{
    public function test_a_global_admin_holds_every_permission_a_role_can_give_through_a_role_that_lists_no_other(): void
    {
        $admin = $this->person();
        $this->grantRoleTo($admin, $this->role([Permission::SystemGlobalAdmin]));
        $caller = $this->callerOf($admin);
        $authorizer = $this->app->make(Authorizer::class);
        $other = $this->person();

        foreach (GrantedPermissions::listGrantableToRoles() as $permission) {
            // A permission given only within a limit gives nothing held everywhere, the global admin's included.
            if ($permission->isGrantedOnlyWithinLimit()) {
                $this->assertInstanceOf(Refusal::class, $authorizer->checkAllRecords($caller, $permission), $permission->value);

                continue;
            }
            $this->assertTrue($authorizer->checkOperation($caller, $permission), $permission->value);
            $this->assertTrue($authorizer->checkAllRecords($caller, $permission), $permission->value);
        }
        foreach (Area::cases() as $area) {
            foreach (self::everyPermissionOf([$area]) as $permission) {
                if (! $permission->isGrantedOnlyWithinLimit()) {
                    $this->assertTrue($authorizer->checkRecord($caller, $permission, $other), "{$area->value}: {$permission->value}");

                    break;
                }
            }
        }
        foreach ([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::ReportsReportRunExportPersonalData, Permission::SystemPluginSettingEdit] as $permission) {
            $this->assertTrue($authorizer->checkRecord($caller, $permission, $other), $permission->value);
        }
        $this->assertTrue($authorizer->checkOperation($caller, Permission::MembersPlanCreate));
        $this->assertTrue($authorizer->checkOperation($caller, Permission::MoneyInvoiceCreate));
        $this->assertRefused('permissionMissing', $authorizer->checkAllRecords($caller, Permission::ReportsSavedViewMineView), 'A permission no role gives is reached through its relationship alone.');
    }

    #[Group('slow')]
    public function test_the_reads_of_who_may_do_what_name_the_global_admin_for_every_permission_and_the_role_that_gives_it(): void
    {
        $admin = $this->person();
        $role = $this->role([Permission::SystemGlobalAdmin]);
        $this->grantRoleTo($admin, $role);
        // A permission given only within a limit gives nothing held everywhere, so no role held everywhere names it.
        $every = array_values(array_filter(GrantedPermissions::listGrantableToRoles(), static fn (Permission $permission): bool => ! $permission->isGrantedOnlyWithinLimit()));

        $held = $this->app->make(StatusPermissions::class)->listGrantedWithoutRecords($this->callerOf($admin));
        $this->assertSame([], array_values(array_udiff($every, $held, static fn (Permission $a, Permission $b): int => strcmp($a->value, $b->value))), 'What the signed-in person holds, which the frontend reads, is every permission.');

        $reader = $this->signedIn($this->admin());
        $byKey = [];
        $cursor = null;
        do {
            $listed = $this->callOperation('GET', '/api/v1/people/'.$admin->public_id.'/permissions?limit=200'.($cursor === null ? '' : '&cursor='.rawurlencode($cursor)), headers: $reader)->assertStatus(200);
            $byKey = [...$byKey, ...array_column((array) $listed->json('items'), 'roles', 'permission')];
            $next = $listed->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        foreach ($every as $permission) {
            $this->assertArrayHasKey($permission->value, $byKey, $permission->value);
            $this->assertSame([$role->public_id], array_column($byKey[$permission->value], 'id'), $permission->value);
        }

        $holdings = $this->app->make(RoleGrantReader::class);
        foreach ([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPlanCreate, Permission::MembersPlanEdit, Permission::SystemScheduledJobCreate, Permission::SystemScheduledJobDelete] as $permission) {
            $mine = array_values(array_filter($holdings->listHolders($permission), static fn (PermissionHolderGrants $holderGrants): bool => $holderGrants->person->id === $admin->id));
            $this->assertCount(1, $mine, $permission->value);
            $this->assertSame([$role->id], array_map(static fn (Role $given): int => $given->id, $mine[0]->roles), $permission->value);
            $this->assertSame([], $mine[0]->limitedTo, $permission->value);
        }
    }

    public function test_the_second_factor_still_holds_for_a_global_admin_and_their_personal_token_holds_what_they_hold(): void
    {
        $powers = new SwitchedRolePowers;
        $this->swap(RolePowers::class, $powers);
        $this->app->forgetInstance(Authorizer::class);
        $this->app->forgetInstance(PermissionFunction::class);
        $authorizer = $this->app->make(Authorizer::class);
        $admin = $this->person();
        $this->grantRoleTo($admin, $this->role([Permission::SystemGlobalAdmin]));

        $powers->live = false;
        $caller = $this->callerOf($admin);
        $this->assertRefused('secondFactorNeeded', $authorizer->checkOperation($caller, Permission::MembersPlanCreate));
        $this->assertRefused('secondFactorNeeded', $authorizer->checkOperation($caller, Permission::SystemGlobalAdmin));
        $this->assertRefused('secondFactorNeeded', $authorizer->checkAllRecords($caller, Permission::MembersPersonSuspend));

        $powers->live = true;
        $this->app->make(GrantsMemo::class)->forget();
        $personal = $this->personalTokenCallerOf($admin);
        $this->assertTrue($authorizer->checkOperation($personal, Permission::MembersPlanCreate), 'A personal token holds what its person holds while the role\'s powers count.');
        $this->assertTrue($authorizer->checkOperation($personal, Permission::SystemGlobalAdmin));
    }

    public function test_a_global_admin_is_still_asked_to_reauthenticate_and_gives_no_role_to_themselves(): void
    {
        $admin = $this->person();
        $role = $this->role([Permission::SystemGlobalAdmin]);
        $this->grantRoleTo($admin, $role);
        $as = $this->signedIn($admin);
        $other = $this->role([Permission::EventsSessionView]);

        $this->reauthentications->given = false;
        $this->callOperation('POST', '/api/v1/people/'.$this->person()->public_id.'/roleGrants', ['roleId' => $other->public_id], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->reauthentications->given = true;
        $this->callOperation('POST', '/api/v1/people/'.$admin->public_id.'/roleGrants', ['roleId' => $other->public_id], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'ownRoles');
        $this->assertFalse($this->stored(RoleGrant::class)->where('person_id', $admin->id)->where('role_id', $other->id)->exists());
        $raised = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->grantRole($admin, $this->role(self::everyPermissionOf([Area::Money])), null, ActedBy::person($admin)));
        $this->assertInstanceOf(Refusal::class, $raised);
        $this->assertSame('ownRoles', $raised->code->value);
    }

    public function test_a_role_with_the_global_admin_permission_is_refused_any_other_and_a_rename_goes_through(): void
    {
        $role = $this->role([Permission::SystemGlobalAdmin]);
        $this->grantRoleTo($this->person(), $role);
        $as = $this->signedIn($this->admin());
        $path = '/api/v1/roles/'.$role->public_id;
        $more = [Permission::SystemGlobalAdmin->value, Permission::MoneyInvoiceCreate->value];

        $this->callOperation('PATCH', $path, ['permissions' => $more], $this->withTagOf($path, $as))->assertStatus(422)
            ->assertJsonPath('error.code', 'roleHasAllPermissions')->assertJsonPath('error.message', 'This role has all permissions, so it can\'t be given others one by one.');
        $this->callOperation('PATCH', $path, ['name' => 'Renamed '.$this->ids->next()->value, 'permissions' => $more], $this->withTagOf($path, $as))->assertStatus(422)->assertJsonPath('error.code', 'roleHasAllPermissions');
        $this->assertFalse($this->stored(RolePermission::class)->where('role_id', $role->id)->where('permission', Permission::MoneyInvoiceCreate->value)->exists());

        $name = 'Renamed '.$this->ids->next()->value;
        $this->callOperation('PATCH', $path, ['name' => $name, 'permissions' => [Permission::SystemGlobalAdmin->value, Permission::SystemCallerAddressState->value, Permission::SystemSignInPass->value]], $this->withTagOf($path, $as))->assertStatus(200)->assertJsonPath('name', $name);
        $this->callOperation('PATCH', $path, ['name' => $name.' again'], $this->withTagOf($path, $as))->assertStatus(200)->assertJsonPath('name', $name.' again');
        $plain = $this->role([Permission::EventsSessionView]);
        $this->callOperation('PATCH', '/api/v1/roles/'.$plain->public_id, ['permissions' => [Permission::EventsSessionView->value, Permission::MoneyInvoiceCreate->value]], $this->withTagOf('/api/v1/roles/'.$plain->public_id, $as))->assertStatus(200)->assertJsonPath('permissions', [Permission::EventsSessionView->value, Permission::MoneyInvoiceCreate->value]);
    }

    public function test_a_key_made_by_a_global_admin_may_be_given_any_permission_a_role_gives_and_no_mine_permission(): void
    {
        $admin = $this->person();
        $this->grantRoleTo($admin, $this->role([Permission::SystemGlobalAdmin]));
        $rules = $this->app->make(KeyGrantRules::class);

        $this->assertSame(IntegrationKeyType::General, $rules->typeForNamedMaker($admin, [Permission::MembersPlanCreate, Permission::MembersPlanEdit, Permission::SystemJobView, Permission::SystemScheduledJobView, Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]));
        $refused = $rules->typeForNamedMaker($admin, [Permission::EventsRegistrationMineCreate]);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('permissionNotHeld', $refused->code->value);
    }

    /**
     * Assert an answer is a refusal of a code.
     *
     * @param  string  $code  The code.
     * @param  true|Refusal  $result  The answer.
     * @param  string  $message  What a failure says.
     */
    private function assertRefused(string $code, true|Refusal $result, string $message = ''): void
    {
        $this->assertInstanceOf(Refusal::class, $result, $message);
        $this->assertSame($code, $result->code->value, $message);
    }
}
