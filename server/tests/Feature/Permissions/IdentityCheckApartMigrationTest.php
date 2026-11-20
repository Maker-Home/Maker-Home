<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\RenewalMethod;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Certifications\CertificationPermissionApart;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\HoldingsMemo;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Api\TokenChoice;
use App\Support\Certifications\CertificationFacts;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\LevelPermissions;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * Recording an identity check and reading the checks stand apart from the levels, and nobody loses either
 * (docs/design.md MEM-18, MEM-22, PRM-2, PRM-3). Until now the members area gave them: recording at edit
 * or above, reading at view or above, which is the rule this test holds as what was held before. A fresh
 * install's starting roles carry each by name exactly where their members level gave it. On a system
 * already installed, each starting role, a role of an admin's own at each level of the members area, and
 * a certification at each level, are found as the old catalogue left them, carrying neither by name; after
 * the migration each person who holds one, and an integration key made by each, holds the two exactly as
 * before. A personal token narrowed to entries of the choice reaches each through the same entries as
 * before, so what its person holds decides it as before. A second run changes nothing. Everything is rolled back afterwards, since the migration reads every role and
 * certification of the run.
 */
final class IdentityCheckApartMigrationTest extends PermissionsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'migrations/2026_11_19_706101_give_the_identity_check_permissions_by_name_where_the_members_level_gave_them.php';

    /** The two permissions. */
    private const array TWO = [Permission::MembersIdentityCheckRecord, Permission::MembersIdentityCheckView];

    public function test_both_stand_apart_and_no_level_gives_either(): void
    {
        foreach (self::TWO as $permission) {
            $this->assertTrue(LevelPermissions::standsApart($permission), "{$permission->value} stands apart.");
            $this->assertNotContains($permission, LevelPermissions::includedBy(Area::Members, Level::Manage));
        }
    }

    public function test_a_fresh_installs_starting_roles_carry_each_exactly_where_their_members_level_gave_it(): void
    {
        foreach (StartingRoles::all() as $role) {
            $this->assertSame(self::before($role->levels), array_values(array_filter(self::TWO, static fn (Permission $permission): bool => in_array($permission, $role->gives(), true))), $role->name);
        }
    }

    public function test_after_the_migration_every_holder_of_a_role_a_certification_or_a_key_holds_the_two_as_before(): void
    {
        DB::beginTransaction();
        try {
            $roles = $this->app->make(RoleHoldings::class);
            $subjects = [];
            foreach (StartingRoles::all() as $definition) {
                $role = $roles->inUse()->where('starting_key', StartingRoles::keyOf($definition->name))->orderBy('id')->first();
                $this->assertInstanceOf(Role::class, $role);
                $this->asOldCatalogueLeftIt($role);
                $subjects['starting role '.$definition->name] = [$this->holderOf($role), $role->levels()];
            }
            foreach (Level::cases() as $level) {
                $role = $this->role(['members' => $level->value, 'events' => 'view'], [Permission::MembersOrientationPhotoSet]);
                $subjects['a role at '.$level->value] = [$this->holderOf($role), $role->levels()];
                $certification = $this->certificationAt($level);
                $subjects['a certification at '.$level->value] = [$this->holderOfCertification($certification), $certification->levels()];
            }
            $keys = [];
            foreach ($subjects as $name => [$person]) {
                $keys[$name] = $this->keyOf($person);
            }
            (require database_path(self::MIGRATION))->up();
            $this->app->make(HoldingsMemo::class)->forget();

            foreach ($subjects as $name => [$person, $levels]) {
                $this->assertSame(self::before($levels), $this->heldBy($person), "The holder of {$name} holds the two as before.");
                $this->assertSame(self::before($levels), $this->heldByKey($keys[$name]), "A key made by the holder of {$name} holds the two as before.");
            }
            $written = static fn (): array => [DB::table('role_permissions_apart')->max('updated_at'), DB::table('role_permissions_apart')->count(), DB::table('certification_permissions_apart')->count(), DB::table('roles')->max('updated_at')];
            $after = $written();
            (require database_path(self::MIGRATION))->up();
            $this->assertSame($after, $written(), 'Run again, it changes nothing.');
        } finally {
            DB::rollBack();
            $this->app->make(HoldingsMemo::class)->forget();
        }
    }

    public function test_a_narrowed_personal_token_reaches_each_through_the_entries_it_did_before(): void
    {
        $this->assertSame([TokenScope::MembersChange], TokenChoice::entriesIncluding(Permission::MembersIdentityCheckRecord, true), 'Recording a check: members, read and change.');
        $this->assertTrue(TokenChoice::needsRolePowers(Permission::MembersIdentityCheckRecord), 'Recording a check asks the admin work beside it.');
        $this->assertSame([TokenScope::MembersRead, TokenScope::MembersChange], TokenChoice::entriesIncluding(Permission::MembersIdentityCheckView, false), 'Reading the checks: members, read.');
        $this->assertFalse(TokenChoice::needsRolePowers(Permission::MembersIdentityCheckView), 'A person reads their own checks without the admin work.');
    }

    /**
     * What a record with these levels held of the two before they stood apart: recording at members edit
     * or above, reading at members view or above.
     *
     * @param  AreaLevels  $levels  Its levels.
     * @return list<Permission>
     */
    private static function before(AreaLevels $levels): array
    {
        $members = $levels->of(Area::Members);

        return array_values(array_filter([
            $members->includes(Level::Edit) ? Permission::MembersIdentityCheckRecord : null,
            $members->includes(Level::View) ? Permission::MembersIdentityCheckView : null,
        ]));
    }

    /**
     * Take the two off a starting role, as the catalogue before they stood apart left it, keeping what
     * else it carries; the transaction gives it back.
     *
     * @param  Role  $role  The starting role.
     */
    private function asOldCatalogueLeftIt(Role $role): void
    {
        $carried = $this->app->make(RoleHoldings::class)->apartOf([$role])[$role->id] ?? [];
        $kept = array_values(array_filter($carried, static fn (Permission $permission): bool => ! in_array($permission, self::TWO, true)));
        $this->assertInstanceOf(Role::class, $this->asSomeone(fn (): Role|Refusal => $this->app->make(RoleService::class)->change($role, null, null, $kept, ActedBy::system())));
    }

    /**
     * A new person given a role.
     *
     * @param  Role  $role  The role.
     */
    private function holderOf(Role $role): Person
    {
        $person = $this->person();
        $this->give($person, $role);

        return $person;
    }

    /**
     * A certification made now that carries a level in the members area and nothing by name, as the old
     * catalogue left one.
     *
     * @param  Level  $level  Its level in the members area.
     */
    private function certificationAt(Level $level): Certification
    {
        $certification = $this->asSomeone(fn (): Certification => $this->app->make(Certifications::class)->create(new CertificationFacts('Carrying '.$this->ids->next()->value, '', null, null, 30, 30, [RenewalMethod::Grant], null, null, true)));
        $this->asSomeone(static fn (): bool => DB::transaction(static function () use ($certification, $level): bool {
            $certification->setAttribute('members_level', $level->value);

            return $certification->save();
        }));
        $this->assertSame(0, (new CertificationPermissionApart)->newQuery()->where('certification_id', $certification->id)->count());

        return $certification->refresh();
    }

    /**
     * A new person granted a certification by hand, by the system.
     *
     * @param  Certification  $certification  The certification.
     */
    private function holderOfCertification(Certification $certification): Person
    {
        $person = $this->person();
        $holding = $this->asSomeone(fn (): CertificationHolding|Refusal => DB::transaction(fn (): CertificationHolding|Refusal => $this->app->make(CertificationHoldings::class)->grant(
            $person,
            (new Certification)->newQuery()->whereKey($certification->id)->lockForUpdate()->firstOrFail(),
            GrantMethod::Hand,
            ActedBy::system(),
            null,
        )));
        $this->assertInstanceOf(CertificationHolding::class, $holding);

        return $person;
    }

    /**
     * An integration key a person makes, given the two.
     *
     * @param  Person  $maker  Who makes it.
     */
    private function keyOf(Person $maker): MadeKey
    {
        return $this->asSomeone(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Checks key '.$this->ids->next()->value, self::TWO, null, null, $maker->publicId()));
    }

    /**
     * Which of the two a person holds now, in the catalogue's order.
     *
     * @param  Person  $person  The person.
     * @return list<Permission>
     */
    private function heldBy(Person $person): array
    {
        $holdings = $this->app->make(RoleHoldings::class)->of($person->id);

        return array_values(array_filter(self::TWO, static fn (Permission $permission): bool => $holdings->gives($permission)));
    }

    /**
     * Which of the two a key holds now, in the catalogue's order.
     *
     * @param  MadeKey  $made  The key.
     * @return list<Permission>
     */
    private function heldByKey(MadeKey $made): array
    {
        $held = $this->app->make(IntegrationKeyService::class)->standingOf($made->key)->held;

        return array_values(array_filter(self::TWO, static fn (Permission $permission): bool => in_array($permission, $held, true)));
    }
}
