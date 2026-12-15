<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\People\PersonMerger;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Audit\RecordGone;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * The roles' lock (docs/design.md PRM-7; the RoleService header): every change of a role or a holding
 * waits for it, and reads what it decides on again once it holds it, so a change that waited behind
 * another acts on what that one left. Another connection holding the lock stands for another process;
 * a crossing change run just before the lock is taken stands for one that committed while this waited.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RolesLockTest extends PermissionsTestCase
{
    public function test_every_change_of_a_role_or_a_holding_waits_for_the_lock(): void
    {
        $admin = $this->admin();
        $person = $this->person();
        $role = $this->role([Permission::EventsSessionView]);
        $grant = $this->grantRoleTo($person, $this->role());
        $merged = $this->person();
        $this->crossing();
        $roles = $this->app->make(RoleService::class);
        $grants = $this->app->make(RoleGrantService::class);
        $other = $this->otherConnection();
        $other->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([RoleService::LOCK]);
        $before = [DB::table('roles')->count(), DB::table('role_grants')->count(), DB::table('role_permissions')->count()];

        try {
            $changes = [
                'create' => fn (): Role|Refusal => $roles->createAs(new RoleDefinition('Waiting '.$this->ids->next()->value, []), ActedBy::person($admin)),
                'change' => fn (): Role|Refusal => $roles->change($role, 'Waiting', null, ActedBy::person($admin)),
                'retire' => fn (): true|Refusal => $roles->retire($role, ActedBy::person($admin)),
                'give' => fn (): RoleGrant|Refusal => $grants->grantRole($this->person(), $role, null, ActedBy::person($admin)),
                'changeEnd' => fn (): RoleGrant|Refusal => $grants->changeEnd($grant, CarbonImmutable::now()->addDay(), ActedBy::person($admin)),
                'end' => fn (): true|Refusal => $grants->end($grant, ActedBy::person($admin)),
                'make' => fn (): RoleGrant => $this->app->make(SystemAdmins::class)->grant($this->person()),
                'merge' => fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($person, $merged),
            ];
            foreach ($changes as $name => $change) {
                try {
                    $this->asSomeone($change);
                    $this->fail("{$name} did not wait for the roles' lock.");
                } catch (\RuntimeException $exception) {
                    $this->assertStringContainsString('held the lock past the wait', $exception->getMessage(), $name);
                }
            }
        } finally {
            $other->exec('SELECT pg_advisory_unlock_all()');
        }

        $this->assertSame($before, [DB::table('roles')->count(), DB::table('role_grants')->count(), DB::table('role_permissions')->count()]);
        $this->assertNull($grant->fresh()?->ends_at);
        $this->assertNull($merged->fresh()?->merged_into_person_id);
    }

    #[Group('slow')]
    public function test_the_second_of_two_crossing_ends_of_the_last_two_system_admins_is_refused(): void
    {
        $first = $this->admin();
        $this->withOnlyAdmin($first, function () use ($first): void {
            $second = $this->admin();
            $one = $this->limitedAdmin();
            $two = $this->limitedAdmin();
            $firstGrant = $this->lastingGrantOf($first);
            $secondGrant = $this->lastingGrantOf($second);
            $this->crossing(function () use ($firstGrant, $one): void {
                $this->assertTrue($this->app->make(RoleGrantService::class)->end($firstGrant, ActedBy::person($one)));
            });

            $result = $this->asSomeone(fn (): true|Refusal => $this->app->make(RoleGrantService::class)->end($secondGrant, ActedBy::person($two)));

            $this->assertInstanceOf(Refusal::class, $result);
            $this->assertSame('lastSystemAdmin', $result->code->value);
            $this->assertNotNull($firstGrant->fresh()?->ends_at);
            $this->assertNull($secondGrant->fresh()?->ends_at);
            $this->assertSame([$second->id], $this->app->make(RoleGrantReader::class)->lastingSystemAdmins());
        });
    }

    #[Group('slow')]
    public function test_an_end_crossing_a_change_of_end_or_of_the_role_leaves_a_system_admin(): void
    {
        $first = $this->admin();
        $this->withOnlyAdmin($first, function () use ($first): void {
            $second = $this->person();
            $own = $this->role([Permission::SystemGlobalAdmin]);
            $this->grantRoleTo($second, $own);
            $actor = $this->limitedAdmin();
            $firstGrant = $this->lastingGrantOf($first);
            $secondGrant = $this->lastingGrantOf($second);
            $this->crossing(function () use ($firstGrant, $actor): void {
                $this->assertTrue($this->app->make(RoleGrantService::class)->end($firstGrant, ActedBy::person($actor)));
            });

            $changed = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->changeEnd($secondGrant, CarbonImmutable::now()->addDay(), ActedBy::person($actor)));
            $this->assertInstanceOf(Refusal::class, $changed);
            $this->assertSame('lastSystemAdmin', $changed->code->value);

            $this->crossing();
            $retitled = $this->asSomeone(fn (): Role|Refusal => $this->app->make(RoleService::class)->change($own, null, [], ActedBy::person($actor)));
            $this->assertInstanceOf(Refusal::class, $retitled);
            $this->assertSame('lastSystemAdmin', $retitled->code->value);
            $this->assertSame([$second->id], $this->app->make(RoleGrantReader::class)->lastingSystemAdmins());
        });
    }

    public function test_a_change_that_waited_behind_an_end_acts_on_the_holding_as_it_is_now(): void
    {
        $actor = $this->limitedAdmin();
        $person = $this->person();
        $grant = $this->grantRoleTo($person, $this->role([Permission::EventsSessionView]), CarbonImmutable::now()->addDays(3));
        $this->crossing(function () use ($grant, $actor): void {
            $this->assertTrue($this->app->make(RoleGrantService::class)->end($grant, ActedBy::person($actor)));
        });

        $result = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->changeEnd($grant, null, ActedBy::person($actor)));

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame('notFound', $result->code->value);
        $this->assertNotNull($grant->fresh()?->ends_at, 'The ended holding does not count again.');
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_type', 'roleGrant')->where('record_public_id', $grant->public_id)->orderBy('sequence')->pluck('action')->all());
    }

    public function test_a_role_retired_while_a_give_waited_is_not_given(): void
    {
        $actor = $this->limitedAdmin();
        $person = $this->person();
        $role = $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]);
        $found = $this->app->make(RoleService::class)->find($role->public_id);
        $this->assertInstanceOf(Role::class, $found);
        $this->crossing(function () use ($role, $actor): void {
            $this->assertTrue($this->app->make(RoleService::class)->retire($role, ActedBy::person($actor)));
        });

        $result = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->grantRole($person, $found, null, ActedBy::person($actor)));

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame('unknownReference', $result->code->value);
        $this->assertSame(0, DB::table('role_grants')->where('person_id', $person->id)->count());
    }

    public function test_a_role_changed_while_a_change_waited_is_changed_as_stored(): void
    {
        $actor = $this->limitedAdmin();
        $role = $this->role([Permission::EventsSessionView]);
        $this->crossing(function () use ($role, $actor): void {
            $this->assertInstanceOf(Role::class, $this->app->make(RoleService::class)->change($role, null, [Permission::EventsSessionView, Permission::EventsSessionEdit], ActedBy::person($actor)));
        });

        $changed = $this->asSomeone(fn (): Role|Refusal => $this->app->make(RoleService::class)->change($role, null, [Permission::EventsSessionView, Permission::EventsSessionEdit, Permission::EventsSessionCancel], ActedBy::person($actor)));

        $this->assertInstanceOf(Role::class, $changed);
        $this->assertSame(['events.session.view', 'events.session.edit', 'events.session.cancel'], DB::table('role_permissions')->where('role_id', $role->id)->orderBy('id')->pluck('permission')->all(), 'The waiting change adds only what the stored list lacks.');
        $made = DB::table('role_permissions')->where('role_id', $role->id)->pluck('public_id')->all();
        $this->assertSame(3, DB::table('audit_entries')->where('record_type', 'rolePermission')->whereIn('record_public_id', $made)->where('action', 'created')->count(), 'Each permission is written once.');
    }

    public function test_a_give_to_a_person_merged_meanwhile_writes_nothing(): void
    {
        $actor = $this->limitedAdmin();
        $kept = $this->person();
        $merged = $this->person();
        $role = $this->role();
        $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged));

        try {
            $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->grantRole($merged, $role, null, ActedBy::person($actor)));
            $this->fail('A role was given to a person merged into another.');
        } catch (RecordGone) {
        }

        $this->assertSame(0, DB::table('role_grants')->whereIn('person_id', [$kept->id, $merged->id])->count());
    }

    public function test_an_admin_removed_while_their_change_waited_is_refused(): void
    {
        $removed = $this->limitedAdmin();
        $remover = $this->limitedAdmin();
        $person = $this->person();
        $role = $this->role([Permission::EventsSessionView]);
        $grant = $this->grantRoleTo($person, $this->role([Permission::EventsSessionView, Permission::EventsSessionEdit]));
        $removedGrant = $this->stored(RoleGrant::class)->where('person_id', $removed->id)->firstOrFail();
        $this->crossing(function () use ($removedGrant, $remover): void {
            $this->assertTrue($this->app->make(RoleGrantService::class)->end($removedGrant, ActedBy::person($remover)));
        });
        $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::person($removed)));

        $roles = $this->app->make(RoleService::class);
        $grants = $this->app->make(RoleGrantService::class);
        $answers = [
            'give' => $this->asSomeone(fn (): RoleGrant|Refusal => $grants->grantRole($this->person(), $role, null, ActedBy::person($removed))),
            'changeEnd' => $this->asSomeone(fn (): RoleGrant|Refusal => $grants->changeEnd($grant, CarbonImmutable::now()->addDay(), ActedBy::person($removed))),
            'end' => $this->asSomeone(fn (): true|Refusal => $grants->end($grant, ActedBy::person($removed))),
            'create' => $this->asSomeone(fn (): Role|Refusal => $roles->createAs(new RoleDefinition('Late '.$this->ids->next()->value, []), ActedBy::person($removed))),
            'change' => $this->asSomeone(fn (): Role|Refusal => $roles->change($role, 'Late', null, ActedBy::person($removed))),
            'retire' => $this->asSomeone(fn (): true|Refusal => $roles->retire($role, ActedBy::person($removed))),
        ];

        foreach ($answers as $name => $result) {
            $this->assertInstanceOf(Refusal::class, $result, $name);
            $this->assertSame('permissionMissing', $result->code->value, $name);
        }
        $this->assertNull($grant->fresh()?->ends_at);
        $this->assertSame(1, DB::table('role_grants')->where('person_id', $person->id)->count(), 'The first give was refused as well.');
        $this->assertNull($role->fresh()?->retired_at);
    }

    /**
     * The person's holding of a role that carries the global admin permission, with no end.
     *
     * @param  Person  $person  The person.
     */
    private function lastingGrantOf(Person $person): RoleGrant
    {
        $roleKeys = DB::table('role_permissions')->where('permission', Permission::SystemGlobalAdmin->value)->pluck('role_id')->all();
        $grant = $this->app->make(RoleGrantReader::class)->current()->where('person_id', $person->id)->whereIn('role_id', $roleKeys)->whereNull('ends_at')->first();
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return $grant;
    }

    /**
     * A connection of its own to the run's database, as another process would have.
     */
    private function otherConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }
}
