<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Permissions\Role;
use App\Models\Permissions\RolePermissionApart;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The roles (docs/design.md PRM-2, PRM-3, PRM-7, D58): the one place a role is made, changed, retired,
 * found and listed. Whether the caller may do any of it is the permission function's, asked before.
 *
 * Every change is one transaction, joined to the caller's when one is open, under the lock every change
 * of a role or a holding takes, so two changes never both see a system admin the other is taking away.
 * A change that would leave nobody holding the global admin permission with no end is refused as
 * `lastSystemAdmin`, and a role still given to someone is not retired (`roleStillHeld`). A change takes
 * effect on the next request of everyone who holds the role (SEC-21).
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
     */
    public function __construct(
        private ConnectionInterface $database,
        private NamedLock $locks,
        private RoleHoldings $holdings,
        private HoldingsMemo $memo,
        private CursorPager $pager,
        private ClockInterface $clock,
    ) {}

    /**
     * Make a role.
     *
     * @param  RoleDefinition  $definition  What it says.
     */
    public function create(RoleDefinition $definition): Role
    {
        return $this->database->transaction(function () use ($definition): Role {
            $this->lock();
            $role = new Role(['name' => $definition->name]);
            $role->setLevels($definition->levels);
            $role->save();
            foreach ($definition->permissionsApart as $permission) {
                (new RolePermissionApart(['role_id' => $role->id, 'permission' => $permission]))->save();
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
     * @return Role|Refusal A refusal with code `lastSystemAdmin` when the role would no longer carry the
     *                      global admin permission and nobody else would hold it with no end.
     */
    public function change(Role $role, ?string $name, ?AreaLevels $levels, ?array $permissionsApart): Role|Refusal
    {
        return $this->database->transaction(function () use ($role, $name, $levels, $permissionsApart): Role|Refusal {
            $this->lock();
            $carried = $this->holdings->apartOf([$role])[$role->id] ?? [];
            if ($permissionsApart !== null && in_array(Permission::SystemGlobalAdmin, $carried, true)
                && ! in_array(Permission::SystemGlobalAdmin, $permissionsApart, true)
                && $this->wouldLeaveNoSystemAdmin(null, $role->id)) {
                return self::lastSystemAdmin();
            }
            if ($name !== null) {
                $role->name = $name;
            }
            if ($levels !== null) {
                $role->setLevels($levels);
            }
            $role->save();
            if ($permissionsApart !== null) {
                foreach (RolePermissionApart::query()->where('role_id', $role->id)->orderBy('id')->get() as $row) {
                    if (! in_array($row->permission, $permissionsApart, true)) {
                        $row->delete();
                    }
                }
                foreach ($permissionsApart as $permission) {
                    if (! in_array($permission, $carried, true)) {
                        (new RolePermissionApart(['role_id' => $role->id, 'permission' => $permission]))->save();
                    }
                }
            }
            $this->memo->forget();

            return $role;
        });
    }

    /**
     * Retire a role: it gives nothing from now on and is found by no lookup again.
     *
     * @param  Role  $role  A role in use.
     * @return true|Refusal A refusal with code `roleStillHeld` while someone holds it.
     */
    public function retire(Role $role): true|Refusal
    {
        return $this->database->transaction(function () use ($role): true|Refusal {
            $this->lock();
            if ($this->holdings->current()->where('role_id', $role->id)->exists()) {
                return new Refusal(RefusalCode::RoleStillHeld, 'Someone still holds this role. End each holding first.', 'The role is still given to someone; end every holding of it before it is retired.');
            }
            $role->retired_at = CarbonImmutable::instance($this->clock->now())->utc();
            $role->save();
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
     * The refusal of a change that would leave no system admin.
     */
    public static function lastSystemAdmin(): Refusal
    {
        return new Refusal(RefusalCode::LastSystemAdmin, 'This would leave nobody who can give roles. Make someone else a system admin first.', 'The change would leave nobody holding system.globalAdmin through a holding with no end.');
    }
}
