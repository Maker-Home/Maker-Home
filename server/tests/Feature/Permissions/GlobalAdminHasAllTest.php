<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\StandingPermissions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Services\Permissions\HoldingsMemo;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleHoldings;
use App\Support\ActedBy;
use App\Support\Permissions\LevelPermissions;
use App\Support\Permissions\PermissionHolding;
use App\Support\Refusal;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Permissions\SwitchedRolePowers;

/**
 * A person who holds the global admin permission passes every permission check (docs/design.md D295,
 * PRM-7, PRM-8, PRM-12, PRM-14, SEC-21, SEC-59): every permission a role can give, at every record,
 * through a role that carries that permission and no level at all, and the reads of who may do what say
 * so. The limits that are not permissions still hold: the second factor a role's powers need, a token's
 * scope, a reauthentication, that nobody gives themselves a role, and that a key is never given a
 * permission for a person only. A permission no role gives, reached only through a relationship to the
 * record, is not given by this one either.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class GlobalAdminHasAllTest extends PermissionsTestCase
{
    public function test_a_global_admin_holds_every_permission_a_role_can_give_whatever_the_role_s_levels(): void
    {
        $admin = $this->person();
        $this->give($admin, $this->role([], [Permission::SystemGlobalAdmin]));
        $caller = $this->callerOf($admin);
        $answers = $this->app->make(PermissionAnswer::class);
        $other = $this->person();

        foreach (LevelPermissions::givenByAnyRole() as $permission) {
            // A permission given only within a limit gives nothing held everywhere, the global admin's included.
            if ($permission->givenOnlyWithinLimit()) {
                $this->assertInstanceOf(Refusal::class, $answers->holdsForEveryRecord($caller, $permission), $permission->value);

                continue;
            }
            $this->assertTrue($answers->forOperation($caller, $permission), $permission->value);
            $this->assertTrue($answers->holdsForEveryRecord($caller, $permission), $permission->value);
        }
        foreach (Area::cases() as $area) {
            foreach (LevelPermissions::includedBy($area, Level::Manage) as $permission) {
                $this->assertTrue($answers->forRecord($caller, $permission, $other), "{$area->value}: {$permission->value}");

                break;
            }
        }
        foreach ([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::ReportsReportRunExportPersonalData, Permission::SystemPluginSettingEdit] as $apart) {
            $this->assertTrue($answers->forRecord($caller, $apart, $other), $apart->value);
        }
        $this->assertTrue($answers->forOperation($caller, Permission::MoneyPlanManage));
        $this->assertTrue($answers->forOperation($caller, Permission::MoneyInvoiceCreate));
        $this->assertRefused('permissionMissing', $answers->holdsForEveryRecord($caller, Permission::ReportsSavedViewOwn), 'A permission no role gives is reached through its relationship alone.');
    }

    #[Group('slow')]
    public function test_the_reads_of_who_may_do_what_name_the_global_admin_for_every_permission_and_the_role_that_gives_it(): void
    {
        $admin = $this->person();
        $role = $this->role([], [Permission::SystemGlobalAdmin]);
        $this->give($admin, $role);
        // A permission given only within a limit gives nothing held everywhere, so no role held everywhere names it.
        $every = array_values(array_filter(LevelPermissions::givenByAnyRole(), static fn (Permission $permission): bool => ! $permission->givenOnlyWithinLimit()));

        $held = $this->app->make(StandingPermissions::class)->heldApartFromRecords($this->callerOf($admin));
        $this->assertSame([], array_values(array_udiff($every, $held, static fn (Permission $a, Permission $b): int => strcmp($a->value, $b->value))), 'What the signed-in person holds, which the frontend reads, is every permission.');

        $listed = $this->callOperation('GET', '/api/v1/people/'.$admin->public_id.'/permissions?limit=200', headers: $this->signedIn($this->admin()))->assertStatus(200);
        $byKey = array_column((array) $listed->json('items'), 'roles', 'permission');
        foreach ($every as $permission) {
            $this->assertArrayHasKey($permission->value, $byKey, $permission->value);
            $this->assertSame([$role->public_id], array_column($byKey[$permission->value], 'id'), $permission->value);
        }

        $holdings = $this->app->make(RoleHoldings::class);
        foreach ([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPlanCreate, Permission::MembersPlanEdit, Permission::SystemScheduledJobCreate, Permission::SystemScheduledJobDelete] as $permission) {
            $mine = array_values(array_filter($holdings->holders($permission), static fn (PermissionHolding $holding): bool => $holding->person->id === $admin->id));
            $this->assertCount(1, $mine, $permission->value);
            $this->assertSame([$role->id], array_map(static fn (Role $given): int => $given->id, $mine[0]->roles), $permission->value);
            $this->assertSame([], $mine[0]->limitedTo, $permission->value);
        }
    }

    public function test_the_second_factor_still_holds_for_a_global_admin_and_their_personal_token_holds_what_they_hold(): void
    {
        $powers = new SwitchedRolePowers;
        $this->app->instance(RolePowers::class, $powers);
        $this->app->forgetInstance(PermissionAnswer::class);
        $this->app->forgetInstance(PermissionFunction::class);
        $answers = $this->app->make(PermissionAnswer::class);
        $admin = $this->person();
        $this->give($admin, $this->role([], [Permission::SystemGlobalAdmin]));

        $powers->live = false;
        $caller = $this->callerOf($admin);
        $this->assertRefused('secondFactorNeeded', $answers->forOperation($caller, Permission::MoneyPlanManage));
        $this->assertRefused('secondFactorNeeded', $answers->forOperation($caller, Permission::SystemGlobalAdmin));
        $this->assertRefused('secondFactorNeeded', $answers->holdsForEveryRecord($caller, Permission::MembersPersonSuspend));

        $powers->live = true;
        $this->app->make(HoldingsMemo::class)->forget();
        $personal = $this->personalTokenCallerOf($admin);
        $this->assertTrue($answers->forOperation($personal, Permission::MoneyPlanManage), 'A personal token holds what its person holds while the role\'s powers count.');
        $this->assertTrue($answers->forOperation($personal, Permission::SystemGlobalAdmin));
    }

    public function test_a_global_admin_is_still_asked_to_reauthenticate_and_gives_no_role_to_themselves(): void
    {
        $admin = $this->person();
        $role = $this->role([], [Permission::SystemGlobalAdmin]);
        $this->give($admin, $role);
        $as = $this->signedIn($admin);
        $other = $this->role(['events' => 'view']);

        $this->reauthentications->given = false;
        $this->callOperation('POST', '/api/v1/people/'.$this->person()->public_id.'/givenRoles', ['roleId' => $other->public_id], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->reauthentications->given = true;
        $this->callOperation('POST', '/api/v1/people/'.$admin->public_id.'/givenRoles', ['roleId' => $other->public_id], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'ownRoles');
        $this->assertFalse($this->stored(RoleGrant::class)->where('person_id', $admin->id)->where('role_id', $other->id)->exists());
        $raised = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->give($admin, $this->role(['money' => 'manage']), null, ActedBy::person($admin)));
        $this->assertInstanceOf(Refusal::class, $raised);
        $this->assertSame('ownRoles', $raised->code->value);
    }

    public function test_a_change_of_the_levels_of_a_role_with_the_global_admin_permission_is_refused_and_a_rename_goes_through(): void
    {
        $role = $this->role(['events' => 'view'], [Permission::SystemGlobalAdmin]);
        $this->give($this->person(), $role);
        $as = $this->signedIn($this->admin());
        $levels = ['members' => 'none', 'money' => 'manage', 'events' => 'view', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'];
        $path = '/api/v1/roles/'.$role->public_id;

        $this->callOperation('PATCH', $path, ['levels' => $levels], $this->withTagOf($path, $as))->assertStatus(422)
            ->assertJsonPath('error.code', 'roleHasAllPermissions')->assertJsonPath('error.message', 'This role has all permissions, so its levels cannot be changed.');
        $this->callOperation('PATCH', $path, ['name' => 'Renamed '.$this->ids->next()->value, 'levels' => $levels], $this->withTagOf($path, $as))->assertStatus(422)->assertJsonPath('error.code', 'roleHasAllPermissions');
        $this->assertSame('none', $this->stored(Role::class)->findOrFail($role->id)->money_level);

        $name = 'Renamed '.$this->ids->next()->value;
        $this->callOperation('PATCH', $path, ['name' => $name, 'levels' => [...$levels, 'money' => 'none']], $this->withTagOf($path, $as))->assertStatus(200)->assertJsonPath('name', $name);
        $this->callOperation('PATCH', $path, ['name' => $name.' again'], $this->withTagOf($path, $as))->assertStatus(200)->assertJsonPath('name', $name.' again');
        $plain = $this->role(['events' => 'view']);
        $this->callOperation('PATCH', '/api/v1/roles/'.$plain->public_id, ['levels' => $levels], $this->withTagOf('/api/v1/roles/'.$plain->public_id, $as))->assertStatus(200)->assertJsonPath('levels.money', 'manage');
    }

    public function test_a_key_made_by_a_global_admin_may_be_given_any_permission_a_role_gives_and_none_only_a_relationship_gives(): void
    {
        $admin = $this->person();
        $this->give($admin, $this->role([], [Permission::SystemGlobalAdmin]));
        $rules = $this->app->make(KeyGrantRules::class);

        $this->assertSame(IntegrationKeyType::General, $rules->typeForNamedMaker($admin, [Permission::MembersPlanCreate, Permission::MembersPlanEdit, Permission::SystemJobView, Permission::SystemScheduledJobView, Permission::MembersPersonSuspend, Permission::MembersPersonReinstate], null));
        $refused = $rules->typeForNamedMaker($admin, [Permission::EventsRegistrationRegister], null);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('permissionNotHeld', $refused->code->value);
    }

    /**
     * Assert an answer is a refusal of a code.
     *
     * @param  string  $code  The code.
     * @param  true|Refusal  $answer  The answer.
     * @param  string  $message  What a failure says.
     */
    private function assertRefused(string $code, true|Refusal $answer, string $message = ''): void
    {
        $this->assertInstanceOf(Refusal::class, $answer, $message);
        $this->assertSame($code, $answer->code->value, $message);
    }
}
