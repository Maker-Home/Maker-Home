<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The rules every change of roles meets, whoever makes it (docs/design.md PRM-3, PRM-6, PRM-7, D141):
 * nobody changes their own roles, the last system admin is never left without the global admin
 * permission, a role still held is not retired, and a system admin is made from the server through the
 * part's own service.
 */
final class RoleRulesTest extends PermissionsTestCase
{
    private RoleService $roles;

    private RoleGrantService $grants;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->roles = $this->app->make(RoleService::class);
        $this->grants = $this->app->make(RoleGrantService::class);
    }

    public function test_nobody_gives_changes_or_ends_a_role_of_their_own(): void
    {
        $admin = $this->admin();
        $role = $this->role(['members' => 'view']);
        $grant = $this->give($admin, $role);
        $before = DB::table('role_grants')->where('person_id', $admin->id)->count();

        $this->assertRefusal('ownRoles', $this->asSomeone(fn (): RoleGrant|Refusal => $this->grants->give($admin, $this->role(), null, $admin)));
        $this->assertRefusal('ownRoles', $this->asSomeone(fn (): RoleGrant|Refusal => $this->grants->changeEnd($grant, CarbonImmutable::now()->addDay(), $admin)));
        $this->assertRefusal('ownRoles', $this->asSomeone(fn (): true|Refusal => $this->grants->end($grant, $admin)));

        $this->assertSame($before, DB::table('role_grants')->where('person_id', $admin->id)->count());
        $this->assertNull($grant->fresh()?->ends_at);
    }

    public function test_the_last_system_admin_keeps_the_role_that_makes_them_one(): void
    {
        $admin = $this->admin();
        $this->withOnlyAdmin($admin, function () use ($admin): void {
            $grant = $this->adminGrantOf($admin->id);
            $role = $this->stored(Role::class)->findOrFail($grant->role_id);
            $other = $this->person();

            $this->assertRefusal('lastSystemAdmin', $this->asSomeone(fn (): true|Refusal => $this->grants->end($grant, $other)));
            $this->assertRefusal('lastSystemAdmin', $this->asSomeone(fn (): RoleGrant|Refusal => $this->grants->changeEnd($grant, CarbonImmutable::now()->addDay(), $other)));
            $this->assertRefusal('lastSystemAdmin', $this->asSomeone(fn (): Role|Refusal => $this->roles->change($role, null, null, [])));
            $this->assertNull($grant->fresh()?->ends_at);
            $this->assertContains(Permission::SystemGlobalAdmin, $this->app->make(RoleHoldings::class)->apartOf([$role])[$role->id]);

            $changed = $this->asSomeone(fn (): RoleGrant|Refusal => $this->grants->changeEnd($grant, null, $other));
            $this->assertInstanceOf(RoleGrant::class, $changed, 'An end taken away never leaves fewer admins.');
            $renamed = $this->asSomeone(fn (): Role|Refusal => $this->roles->change($role, 'Renamed '.$this->ids->next()->value, null, null));
            $this->assertInstanceOf(Role::class, $renamed);
        });
    }

    public function test_a_system_admin_can_be_removed_while_another_one_stays(): void
    {
        $admin = $this->admin();
        $this->withOnlyAdmin($admin, function () use ($admin): void {
            $second = $this->person();
            $this->asSomeone(fn (): RoleGrant => $this->app->make(SystemAdmins::class)->make($second));
            $grant = $this->adminGrantOf($admin->id);

            $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->grants->end($grant, $second)));
            $this->assertSame([$second->id], $this->app->make(RoleHoldings::class)->lastingSystemAdmins());
        });
    }

    public function test_a_role_still_held_is_not_retired_and_one_no_longer_held_is(): void
    {
        $role = $this->role(['events' => 'view']);
        $grant = $this->give($this->person(), $role);

        $this->assertRefusal('roleStillHeld', $this->asSomeone(fn (): true|Refusal => $this->roles->retire($role)));
        $this->assertNotNull($this->roles->find($role->public_id));

        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->grants->end($grant, null)));
        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->roles->retire($role)));
        $this->assertNull($this->roles->find($role->public_id));
        $this->assertNotNull($role->fresh()?->retired_at);
    }

    public function test_a_role_given_for_a_time_ends_by_itself(): void
    {
        $now = CarbonImmutable::now()->startOfSecond();
        $person = $this->person();
        $role = $this->role(['events' => 'view']);
        $grant = $this->give($person, $role, $now->addMinutes(5));

        $this->assertNotNull($this->grants->findCurrent($person, $grant->public_id));
        $this->travelTo($now->addMinutes(5));
        $this->assertNull($this->grants->findCurrent($person, $grant->public_id));
        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->roles->retire($role)), 'A holding that has ended holds nothing.');
    }

    public function test_giving_a_role_already_held_answers_the_holding_there_is(): void
    {
        $person = $this->person();
        $role = $this->role();
        $first = $this->give($person, $role);

        $again = $this->give($person, $role, CarbonImmutable::now()->addDay());

        $this->assertSame($first->id, $again->id);
        $this->assertNull($again->ends_at);
        $this->assertSame(1, DB::table('role_grants')->where('person_id', $person->id)->count());
    }

    public function test_the_command_line_makes_a_system_admin_once_through_the_service(): void
    {
        $person = $this->person();
        $admins = $this->app->make(SystemAdmins::class);

        $grant = $this->asSomeone(fn (): RoleGrant => $admins->make($person));
        $again = $this->asSomeone(fn (): RoleGrant => $admins->make($person));

        $this->assertSame($grant->id, $again->id);
        $this->assertNull($grant->given_by_person_id);
        $this->assertNull($grant->ends_at);
        $this->assertContains($person->id, $this->app->make(RoleHoldings::class)->lastingSystemAdmins());
        $this->assertSame('created', DB::table('audit_entries')->where('record_kind', 'roleGrant')->where('record_public_id', $grant->public_id)->value('action'));
    }

    public function test_with_no_role_carrying_the_global_admin_permission_the_system_admin_role_is_made_again(): void
    {
        DB::beginTransaction();
        try {
            foreach ($this->stored(Role::class)->whereNull('retired_at')->get() as $role) {
                $this->asSomeone(function () use ($role): void {
                    foreach ($this->app->make(RoleHoldings::class)->current()->where('role_id', $role->id)->get() as $grant) {
                        $grant->ends_at = CarbonImmutable::now()->utc();
                        $grant->save();
                    }
                    $this->assertTrue($this->roles->retire($role));
                });
            }
            $person = $this->person();

            $grant = $this->asSomeone(fn (): RoleGrant => $this->app->make(SystemAdmins::class)->make($person));

            $role = $this->stored(Role::class)->findOrFail($grant->role_id);
            $this->assertSame(StartingRoles::SYSTEM_ADMIN, $role->name);
            $this->assertSame([$person->id], $this->app->make(RoleHoldings::class)->lastingSystemAdmins());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * The holding that makes a person a system admin with no end.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function adminGrantOf(int $personKey): RoleGrant
    {
        $roleKeys = DB::table('role_permissions_apart')->where('permission', Permission::SystemGlobalAdmin->value)->pluck('role_id')->all();
        $grant = $this->app->make(RoleHoldings::class)->current()->where('person_id', $personKey)->whereIn('role_id', $roleKeys)->whereNull('ends_at')->first();
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return $grant;
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  string  $code  The code expected.
     * @param  Role|RoleGrant|true|Refusal  $answer  The answer.
     */
    private function assertRefusal(string $code, Role|RoleGrant|true|Refusal $answer): void
    {
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame($code, $answer->code->value);
    }
}
