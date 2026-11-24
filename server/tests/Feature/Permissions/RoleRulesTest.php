<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Permissions\RolePermissionApart;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * The rules every change of roles meets, whoever makes it (docs/design.md PRM-3, PRM-6, PRM-7, D141):
 * nobody changes their own roles, the last system admin is never left without the global admin
 * permission, a role still held is not retired, and a system admin is made from the server through the
 * part's own service.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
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

        $this->assertRefusal('ownRoles', $this->asSomeone(fn (): RoleGrant|Refusal => $this->grants->give($admin, $this->role(), null, ActedBy::person($admin))));
        $this->assertRefusal('ownRoles', $this->asSomeone(fn (): RoleGrant|Refusal => $this->grants->changeEnd($grant, CarbonImmutable::now()->addDay(), ActedBy::person($admin))));
        $this->assertRefusal('ownRoles', $this->asSomeone(fn (): true|Refusal => $this->grants->end($grant, ActedBy::person($admin))));

        $this->assertSame($before, DB::table('role_grants')->where('person_id', $admin->id)->count());
        $this->assertNull($grant->fresh()?->ends_at);
    }

    #[Group('slow')]
    public function test_the_last_system_admin_keeps_the_role_that_makes_them_one(): void
    {
        $admin = $this->admin();
        $this->withOnlyAdmin($admin, function () use ($admin): void {
            $grant = $this->adminGrantOf($admin->id);
            $role = $this->stored(Role::class)->findOrFail($grant->role_id);
            $other = $this->limitedAdmin();

            $this->assertRefusal('lastSystemAdmin', $this->asSomeone(fn (): true|Refusal => $this->grants->end($grant, ActedBy::person($other))));
            $this->assertRefusal('lastSystemAdmin', $this->asSomeone(fn (): RoleGrant|Refusal => $this->grants->changeEnd($grant, CarbonImmutable::now()->addDay(), ActedBy::person($other))));
            $this->assertRefusal('lastSystemAdmin', $this->asSomeone(fn (): Role|Refusal => $this->roles->change($role, null, null, [], ActedBy::person($other))));
            $this->assertNull($grant->fresh()?->ends_at);
            $this->assertContains(Permission::SystemGlobalAdmin, $this->app->make(RoleHoldings::class)->apartOf([$role])[$role->id]);

            $changed = $this->asSomeone(fn (): RoleGrant|Refusal => $this->grants->changeEnd($grant, null, ActedBy::person($other)));
            $this->assertInstanceOf(RoleGrant::class, $changed, 'An end taken away never leaves fewer admins.');
            $renamed = $this->asSomeone(fn (): Role|Refusal => $this->roles->change($role, 'Renamed '.$this->ids->next()->value, null, null, ActedBy::person($other)));
            $this->assertInstanceOf(Role::class, $renamed);
        });
    }

    #[Group('slow')]
    public function test_a_system_admin_can_be_removed_while_another_one_stays(): void
    {
        $admin = $this->admin();
        $this->withOnlyAdmin($admin, function () use ($admin): void {
            $second = $this->person();
            $this->asSomeone(fn (): RoleGrant => $this->app->make(SystemAdmins::class)->make($second));
            $grant = $this->adminGrantOf($admin->id);

            $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->grants->end($grant, ActedBy::person($second))));
            $this->assertSame([$second->id], $this->app->make(RoleHoldings::class)->lastingSystemAdmins());
        });
    }

    public function test_a_role_still_held_is_not_retired_and_one_no_longer_held_is(): void
    {
        $role = $this->role(['events' => 'view']);
        $grant = $this->give($this->person(), $role);

        $this->assertRefusal('roleStillHeld', $this->asSomeone(fn (): true|Refusal => $this->roles->retire($role, ActedBy::system())));
        $this->assertNotNull($this->roles->find($role->public_id));

        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->grants->end($grant, ActedBy::system())));
        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->roles->retire($role, ActedBy::system())));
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
        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->roles->retire($role, ActedBy::system())), 'A holding that has ended holds nothing.');
    }

    public function test_giving_a_role_already_held_answers_the_holding_only_when_it_ends_as_asked(): void
    {
        $person = $this->person();
        $role = $this->role();
        $endsAt = CarbonImmutable::now()->addDays(2)->startOfSecond();
        $first = $this->give($person, $role, $endsAt);

        $same = $this->give($person, $role, $endsAt);
        $longer = $this->asSomeone(fn (): RoleGrant|Refusal => $this->grants->give($person, $role, null, ActedBy::system()));
        $shorter = $this->asSomeone(fn (): RoleGrant|Refusal => $this->grants->give($person, $role, $endsAt->subDay(), ActedBy::system()));

        $this->assertSame($first->id, $same->id);
        $this->assertRefusal('roleAlreadyHeld', $longer);
        $this->assertRefusal('roleAlreadyHeld', $shorter);
        $this->assertEquals($endsAt, $first->fresh()?->ends_at);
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
        $this->assertSame('created', DB::table('audit_entries')->where('record_type', 'roleGrant')->where('record_public_id', $grant->public_id)->value('action'));

        $ending = $this->limitedAdmin();
        $limited = $this->stored(RoleGrant::class)->where('person_id', $ending->id)->firstOrFail();
        $restored = $this->asSomeone(fn (): RoleGrant => $admins->make($ending));
        $this->assertSame($limited->id, $restored->id);
        $this->assertNull($limited->fresh()?->ends_at, 'Made a system admin again, the holding has no end.');
        $this->assertContains($ending->id, $this->app->make(RoleHoldings::class)->lastingSystemAdmins());
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_type', 'roleGrant')->where('record_public_id', $limited->public_id)->orderBy('sequence')->pluck('action')->all());
    }

    public function test_nobody_raises_what_a_role_they_hold_gives_and_lowering_it_is_allowed(): void
    {
        $admin = $this->limitedAdmin();
        $role = $this->role(['events' => 'edit'], [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]);
        $this->give($admin, $role);
        $notHeld = $this->role(['events' => 'edit']);

        $this->assertRefusal('ownRoles', $this->asSomeone(fn (): Role|Refusal => $this->roles->change($role, null, $this->levels(['events' => 'manage']), null, ActedBy::person($admin))));
        $this->assertRefusal('ownRoles', $this->asSomeone(fn (): Role|Refusal => $this->roles->change($role, null, null, [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::SystemGlobalAdmin], ActedBy::person($admin))));
        $this->assertRefusal('ownRoles', $this->asSomeone(fn (): Role|Refusal => $this->roles->change($role, null, $this->levels(['members' => 'view']), null, ActedBy::person($admin))), 'A level in another area is a raise too.');
        $this->assertSame('edit', $this->stored(Role::class)->findOrFail($role->id)->events_level);
        $this->assertSame(['members.person.suspend', 'members.person.reinstate'], DB::table('role_permissions_apart')->where('role_id', $role->id)->pluck('permission')->all());

        $this->assertInstanceOf(Role::class, $this->asSomeone(fn (): Role|Refusal => $this->roles->change($role, 'Lowered '.$this->ids->next()->value, $this->levels(['events' => 'view']), [], ActedBy::person($admin))));
        $this->assertSame('view', $this->stored(Role::class)->findOrFail($role->id)->events_level);
        $this->assertSame(0, DB::table('role_permissions_apart')->where('role_id', $role->id)->count());
        $this->assertInstanceOf(Role::class, $this->asSomeone(fn (): Role|Refusal => $this->roles->change($notHeld, null, $this->levels(['events' => 'manage']), [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate], ActedBy::person($admin))), 'A role one does not hold may be raised.');
        $this->assertInstanceOf(Role::class, $this->asSomeone(fn (): Role|Refusal => $this->roles->change($role, null, $this->levels(['events' => 'manage']), null, ActedBy::system())), 'The command line names nobody.');
    }

    #[Group('slow')]
    public function test_with_no_role_carrying_the_global_admin_permission_the_system_admin_role_is_made_again(): void
    {
        DB::beginTransaction();
        try {
            foreach ($this->stored(Role::class)->whereNull('retired_at')->get() as $role) {
                $this->asSomeone(function () use ($role): void {
                    foreach ($this->app->make(RoleHoldings::class)->inDate()->where('role_id', $role->id)->get() as $grant) {
                        $grant->ends_at = CarbonImmutable::now()->utc();
                        $grant->save();
                    }
                    // The role the system sends notices to is never retired; it carries no global admin.
                    if (! in_array($role->starting_key, array_map(StartingRoles::keyOf(...), StartingRoles::TOLD), true)) {
                        $retired = $this->roles->retire($role, ActedBy::system());
                        $this->assertTrue($retired, $retired instanceof Refusal ? $retired->code->value : '');
                    }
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

    public function test_a_stored_permission_the_catalogue_no_longer_holds_is_left_out_and_the_rest_still_given(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(RoleHoldings::class);
        $this->app->forgetInstance(PermissionAnswer::class);
        $this->app->forgetInstance(PermissionFunction::class);
        $person = $this->person();
        $role = $this->role(['members' => 'view'], [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]);
        $this->give($person, $role);
        $caller = $this->callerOf($person);
        DB::beginTransaction();
        try {
            $this->asSomeone(fn (): bool => (new RolePermissionApart(['role_id' => $role->id, 'permission' => 'members.person.noLongerCatalogued']))->save());
            $holdings = $this->app->make(RoleHoldings::class);

            $this->assertSame([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate], $holdings->apartOf([$role])[$role->id]);
            $this->assertTrue($this->app->make(PermissionAnswer::class)->forOperation($caller, Permission::MembersPersonList));
            $this->assertTrue($log->has('warning', 'A role carries a permission the catalogue no longer holds'));

            $changed = $this->asSomeone(fn (): Role|Refusal => $this->roles->change($role, null, null, [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate], ActedBy::system()));
            $this->assertInstanceOf(Role::class, $changed);
            $this->assertSame(['members.person.suspend', 'members.person.reinstate'], DB::table('role_permissions_apart')->where('role_id', $role->id)->pluck('permission')->all(), 'A change of the role clears it.');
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
     * Levels for a role, every area not named at none.
     *
     * @param  array<string, string>  $named  Area value to level.
     */
    private function levels(array $named): AreaLevels
    {
        $all = [];
        foreach (AreaLevels::everywhere(Level::None)->all() as $area => $none) {
            $all[$area] = Level::from($named[$area] ?? $none->value);
        }

        return new AreaLevels($all);
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  string  $code  The code expected.
     * @param  Role|RoleGrant|true|Refusal  $answer  The answer.
     * @param  string  $message  What a failure says.
     */
    private function assertRefusal(string $code, Role|RoleGrant|true|Refusal $answer, string $message = ''): void
    {
        $this->assertInstanceOf(Refusal::class, $answer, $message);
        $this->assertSame($code, $answer->code->value, $message);
    }
}
