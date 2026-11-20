<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Permissions\Role;
use App\Models\Permissions\RolePermissionApart;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The roles (docs/design.md PRM-2, PRM-3, PRM-7, D58, R58): the one place a role is made, changed,
 * retired, found and listed. Whether the caller may use the operation is the permission function's,
 * asked before.
 *
 * Every change is one transaction, joined to the caller's when one is open, under the lock every change
 * of a role or a holding takes, and reads what it decides on again once it holds the lock: the role, and
 * whether the person or the integration key making the change still holds the global admin permission,
 * so a change that waited behind another never acts on what that one took away. One that no longer holds
 * that permission is refused as `permissionMissing`; the command line and the system, which make a change
 * for nobody, are not asked. A change that would leave nobody holding the global admin permission with no
 * end is refused as `lastSystemAdmin`. A person never raises what a role they hold gives, by a higher
 * level in any area or one more permission apart (`ownRoles`), and a key never raises what a role its
 * maker holds gives: another system admin does; lowering is allowed. A role
 * still given to someone is not retired (`roleStillHeld`). A change takes effect on the next request of
 * everyone who holds the role (SEC-21), and a change of its permissions apart alone still moves the
 * role's own `updated_at` and its trail.
 */
final readonly class RoleService
{
    /** The lock every change of a role or a holding takes. */
    public const string LOCK = 'permissions.roles';

    /** How long a change waits for another to finish, in seconds. */
    private const float LOCK_WAIT = 10.0;

    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  NamedLock  $locks  Takes the lock.
     * @param  RoleHoldings  $holdings  Who holds what now.
     * @param  HoldingsMemo  $memo  Forgets what callers' roles gave, after a change.
     * @param  CursorPager  $pager  Pages the list.
     * @param  ClockInterface  $clock  The time a role is retired at.
     * @param  IntegrationKeyService  $keys  Whether a key that acts still holds the global admin permission.
     * @param  ResponsiblePerson  $responsible  The person a change is made as: the person, or a key's maker.
     */
    public function __construct(
        private ConnectionInterface $database,
        private NamedLock $locks,
        private RoleHoldings $holdings,
        private HoldingsMemo $memo,
        private CursorPager $pager,
        private ClockInterface $clock,
        private IntegrationKeyService $keys,
        private ResponsiblePerson $responsible,
    ) {}

    /**
     * Make a role for nobody: the command line, the system and the starting roles.
     *
     * @param  RoleDefinition  $definition  What it says.
     */
    public function create(RoleDefinition $definition): Role
    {
        $role = $this->createAs($definition, ActedBy::system());
        if ($role instanceof Refusal) {
            throw new \LogicException('A role made for nobody is never refused.');
        }

        return $role;
    }

    /**
     * Make a role for a person or an integration key.
     *
     * @param  RoleDefinition  $definition  What it says.
     * @param  ActedBy  $by  Who makes it; the system for the command line.
     * @return Role|Refusal A refusal with code `permissionMissing` when the person or the key no longer
     *                      holds the global admin permission.
     */
    public function createAs(RoleDefinition $definition, ActedBy $by): Role|Refusal
    {
        return $this->database->transaction(function () use ($definition, $by): Role|Refusal {
            $this->lock();
            $refused = $this->refusalOfActing($by);
            if ($refused !== null) {
                return $refused;
            }
            $role = new Role(['name' => $definition->name]);
            $role->setLevels($definition->levels);
            $role->save();
            foreach ($definition->permissionsApart as $permission) {
                (new RolePermissionApart(['role_id' => $role->id, 'permission' => $permission->value]))->save();
            }
            $this->memo->forget();

            return $role;
        });
    }

    /**
     * Change what a role says; a fact given as null stays as it is.
     *
     * @param  Role  $role  A role in use.
     * @param  ?string  $name  Its new name.
     * @param  ?AreaLevels  $levels  Its new levels.
     * @param  ?list<Permission>  $permissionsApart  Its new permissions apart, each one that stands apart.
     * @param  ActedBy  $by  Who changes it; the system for the command line.
     * @return Role|Refusal The role as stored now, or a refusal: `notFound` for a role retired meanwhile,
     *                      `permissionMissing` when the person or the key no longer holds the global admin
     *                      permission, `roleHasAllPermissions` for a person's or a key's change of the levels of
     *                      a role that carries that permission, `ownRoles` for a raise of a role they, or the key's maker, hold, or `lastSystemAdmin`
     *                      when the role would no longer carry the global admin permission and nobody
     *                      else would hold it with no end.
     */
    public function change(Role $role, ?string $name, ?AreaLevels $levels, ?array $permissionsApart, ActedBy $by): Role|Refusal
    {
        return $this->database->transaction(function () use ($role, $name, $levels, $permissionsApart, $by): Role|Refusal {
            $this->lock();
            $refused = $this->refusalOfActing($by);
            if ($refused !== null) {
                return $refused;
            }
            $stored = $this->holdings->inUse()->whereKey($role->id)->first();
            if ($stored === null) {
                return StandardRefusals::notFound();
            }
            $carried = $this->holdings->apartOf([$stored])[$stored->id] ?? [];
            if (! $by->isSystem() && $levels !== null && in_array(Permission::SystemGlobalAdmin, $carried, true) && $levels->all() !== $stored->levels()->all()) {
                return new Refusal(RefusalCode::RoleHasAllPermissions, 'This role has all permissions, so its levels cannot be changed.', 'The role carries system.globalAdmin, which gives every permission whatever its levels, so a change of its levels is refused (D295).');
            }
            $responsible = $this->responsible->of($by);
            if ($responsible !== null && self::raises($stored, $carried, $levels, $permissionsApart)
                && $this->holdings->current()->where('person_id', $responsible->id)->where('role_id', $stored->id)->exists()) {
                return new Refusal(RefusalCode::OwnRoles, 'Nobody can raise the permissions of a role they have. Another system admin can.', 'The change raises a level or adds a permission apart on a role the caller holds.');
            }
            if ($permissionsApart !== null && in_array(Permission::SystemGlobalAdmin, $carried, true)
                && ! in_array(Permission::SystemGlobalAdmin, $permissionsApart, true)
                && $this->wouldLeaveNoSystemAdmin(null, $stored->id)) {
                return self::lastSystemAdmin();
            }
            if ($name !== null) {
                $stored->name = $name;
            }
            if ($levels !== null) {
                $stored->setLevels($levels);
            }
            $apartChanged = false;
            if ($permissionsApart !== null) {
                $wanted = array_map(static fn (Permission $permission): string => $permission->value, $permissionsApart);
                foreach (RolePermissionApart::query()->where('role_id', $stored->id)->orderBy('id')->get() as $row) {
                    if (! in_array($row->permission, $wanted, true)) {
                        $row->delete();
                        $apartChanged = true;
                    }
                }
                foreach ($permissionsApart as $permission) {
                    if (! in_array($permission, $carried, true)) {
                        (new RolePermissionApart(['role_id' => $stored->id, 'permission' => $permission->value]))->save();
                        $apartChanged = true;
                    }
                }
            }
            if ($apartChanged && ! $stored->isDirty()) {
                $stored->touch();
            } else {
                $stored->save();
            }
            $this->memo->forget();

            return $stored;
        });
    }

    /**
     * Retire a role: it gives nothing from now on and is found by no lookup again.
     *
     * @param  Role  $role  A role in use.
     * @param  ActedBy  $by  Who retires it; the system for the command line.
     * @return true|Refusal A refusal: `notFound` for a role retired meanwhile, `permissionMissing` when
     *                      the person or the key no longer holds the global admin permission, or `roleStillHeld`
     *                      while someone holds it.
     */
    public function retire(Role $role, ActedBy $by): true|Refusal
    {
        return $this->database->transaction(function () use ($role, $by): true|Refusal {
            $this->lock();
            $refused = $this->refusalOfActing($by);
            if ($refused !== null) {
                return $refused;
            }
            $stored = $this->holdings->inUse()->whereKey($role->id)->first();
            if ($stored === null) {
                return StandardRefusals::notFound();
            }
            if ($stored->starting_key !== null && in_array($stored->starting_key, array_map(StartingRoles::keyOf(...), StartingRoles::TOLD), true)) {
                return new Refusal(RefusalCode::NoticesGoToRole, 'The system sends notifications to this role, so it cannot be deleted. Its holdings can be ended.', 'A starting role that notices are sent to is never retired (R211).');
            }
            if ($this->holdings->current()->where('role_id', $stored->id)->exists()) {
                return new Refusal(RefusalCode::RoleStillHeld, 'Someone still has this role. End each holding first.', 'The role is still given to someone; end every holding of it before it is retired.');
            }
            $stored->retired_at = CarbonImmutable::instance($this->clock->now())->utc();
            $stored->save();
            $this->memo->forget();

            return true;
        });
    }

    /**
     * A role in use, by its public id: null for one retired, one never made, or an id of the wrong shape.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Role
    {
        if (preg_match('/^[0-9A-Za-z]{22}$/', $publicId) !== 1) {
            return null;
        }

        return $this->holdings->inUse()->where('public_id', $publicId)->first();
    }

    /**
     * The first role in use that carries a permission apart, oldest first.
     *
     * @param  Permission  $permission  A permission that stands apart.
     */
    public function firstCarrying(Permission $permission): ?Role
    {
        return $this->holdings->inUse()
            ->whereIn('id', RolePermissionApart::query()->where('permission', $permission->value)->select('role_id'))
            ->orderBy('id')->first();
    }

    /**
     * One page of the roles in use, oldest first.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Role>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->holdings->inUse()->orderBy('id');

        /** @var Page<Role>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Whether any role has ever been made, retired ones included: the starting roles are made only into
     * a system that has none.
     */
    public function anyEverMade(): bool
    {
        return Role::query()->exists();
    }

    /**
     * Take the lock every change of a role or a holding takes, inside the open transaction.
     *
     * @throws \RuntimeException When another change holds it past the wait, which is not an answer a
     *                           caller can act on.
     */
    public function lock(): void
    {
        if (! $this->locks->takeForTransaction(self::LOCK, self::LOCK_WAIT)) {
            throw new \RuntimeException('Another change of roles held the lock past the wait.');
        }
    }

    /**
     * Whether leaving out one holding or one role would leave nobody holding the global admin permission
     * with no end, where somebody holds it so now.
     *
     * @param  ?int  $exceptGrantKey  The holding.
     * @param  ?int  $exceptRoleKey  The role.
     */
    public function wouldLeaveNoSystemAdmin(?int $exceptGrantKey, ?int $exceptRoleKey): bool
    {
        return $this->holdings->lastingSystemAdmins() !== []
            && $this->holdings->lastingSystemAdmins($exceptGrantKey, $exceptRoleKey) === [];
    }

    /**
     * The refusal of a person or an integration key that no longer holds the global admin permission,
     * read from the rows now and not from what this request remembered: a person's roles, and for a key
     * what it holds now, which is nothing once it is revoked or ended and nothing beyond what its maker's
     * roles still give. None for the system, which is the command line. Asked under the lock.
     *
     * @param  ActedBy  $by  Who makes the change.
     */
    public function refusalOfActing(ActedBy $by): ?Refusal
    {
        $holds = match (true) {
            $by->person !== null => $this->holdings->of($by->person->id)->givesByRole(Permission::SystemGlobalAdmin),
            $by->key !== null => in_array(Permission::SystemGlobalAdmin, $this->keys->heldBy($by->key->publicId()), true),
            default => true,
        };
        if ($holds) {
            return null;
        }

        return StandardRefusals::permissionMissing(Permission::SystemGlobalAdmin);
    }

    /**
     * Whether a change raises what a role gives: a higher level in any area, or a permission apart it
     * does not carry now.
     *
     * @param  Role  $role  The role as stored.
     * @param  list<Permission>  $carried  The permissions apart it carries now.
     * @param  ?AreaLevels  $levels  The levels asked for, if any.
     * @param  ?list<Permission>  $permissionsApart  The permissions apart asked for, if any.
     */
    private static function raises(Role $role, array $carried, ?AreaLevels $levels, ?array $permissionsApart): bool
    {
        if ($levels !== null) {
            $now = $role->levels();
            foreach (Area::cases() as $area) {
                if (! $now->of($area)->includes($levels->of($area))) {
                    return true;
                }
            }
        }

        return $permissionsApart !== null && array_diff(
            array_map(static fn (Permission $permission): string => $permission->value, $permissionsApart),
            array_map(static fn (Permission $permission): string => $permission->value, $carried),
        ) !== [];
    }

    /**
     * The refusal of a change that would leave no system admin.
     */
    public static function lastSystemAdmin(): Refusal
    {
        return new Refusal(RefusalCode::LastSystemAdmin, 'This would leave nobody who can give roles. Make someone else a system admin first.', 'The change would leave nobody holding system.globalAdmin through a holding with no end.');
    }
}
