<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Certifications\Certification;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleNeededCertification;
use App\Models\Permissions\RolePermission;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Permissions\PermissionSetRules;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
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
 * end is refused as `lastSystemAdmin`. A person never raises what a role they hold gives, by one more
 * permission (`ownRoles`), and a key never raises what a role its
 * maker holds gives: another system admin does; lowering is allowed. A role
 * still given to someone is not retired (`roleStillHeld`), a holding in date that a certification its
 * role needs stops included. What a role needs is set whole (PRM-7), each certification read again under
 * the lock and held for share, so a deletion of it waits or is waited on; one deleted or never made is
 * refused as `unknownReference`. A change takes effect on the next request of
 * everyone who holds the role (SEC-21), and a change of its permissions alone still moves the
 * role's own `updated_at` and its trail.
 *
 * It is one instance for the process, so it holds no connection: it asks for the default connection at
 * each call, as the named lock does, and a transaction it opens is on the connection the lock is taken
 * on, after the process moved to another database too.
 */
final readonly class RoleService
{
    /** The lock every change of a role or a holding takes. */
    public const string LOCK = 'permissions.roles';

    /** How long a change waits for another to finish, in seconds. */
    private const float LOCK_WAIT = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The database, whose default connection every change's transaction runs on, asked at each call.
     * @param  NamedLock  $locks  Takes the lock.
     * @param  RoleGrantReader  $grants  Who holds what now.
     * @param  GrantsMemo  $memo  Forgets what callers' roles gave, after a change.
     * @param  CursorPager  $pager  Pages the list.
     * @param  ClockInterface  $clock  The time a role is retired at.
     * @param  IntegrationKeyService  $keys  Whether a key that acts still holds the global admin permission.
     * @param  ResponsiblePerson  $responsible  The person a change is made as: the person, or a key's maker.
     * @param  RoleNeeds  $needs  The certifications a role is to need, read again under the lock.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private RoleGrantReader $grants,
        private GrantsMemo $memo,
        private CursorPager $pager,
        private ClockInterface $clock,
        private IntegrationKeyService $keys,
        private ResponsiblePerson $responsible,
        private RoleNeeds $needs,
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
     * @param  list<string>  $needs  The public ids of the certifications it needs (PRM-7), each once.
     * @return Role|Refusal A refusal with code `permissionMissing` when the person or the key no longer
     *                      holds the global admin permission, or `unknownReference` naming the field for a
     *                      certification it would need that is deleted or was never made.
     */
    public function createAs(RoleDefinition $definition, ActedBy $by, array $needs = []): Role|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($definition, $by, $needs): Role|Refusal {
            $this->lock();
            $refused = $this->refusalOfActing($by);
            if ($refused !== null) {
                return $refused;
            }
            $needed = $this->needs->inUse($needs, true);
            if ($needed instanceof Refusal) {
                return $needed;
            }
            $role = new Role(['name' => $definition->name]);
            $role->save();
            foreach ($definition->permissions as $permission) {
                (new RolePermission(['role_id' => $role->id, 'permission' => $permission->value]))->save();
            }
            foreach ($needed as $certification) {
                (new RoleNeededCertification(['role_id' => $role->id, 'certification_id' => $certification->id]))->save();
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
     * @param  ?list<Permission>  $permissions  Its new permissions, the whole list, each one a role may hold.
     * @param  ActedBy  $by  Who changes it; the system for the command line.
     * @param  ?list<string>  $needs  The public ids of the certifications it needs from now (PRM-7), each once, set whole; null to keep what it needs.
     * @return Role|Refusal The role as stored now, or a refusal: `notFound` for a role retired meanwhile,
     *                      `unknownReference` naming the field for a certification it would need that is
     *                      deleted or was never made,
     *                      `permissionMissing` when the person or the key no longer holds the global admin
     *                      permission, `roleHasAllPermissions` for a person's or a key's list that gives a role
     *                      that carries that permission any other beside the two marks of a frontend's key, `ownRoles` for a raise of a role they, or the key's maker, hold, or `lastSystemAdmin`
     *                      when the role would no longer carry the global admin permission and nobody
     *                      else would hold it with no end.
     */
    public function change(Role $role, ?string $name, ?array $permissions, ActedBy $by, ?array $needs = null): Role|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($role, $name, $permissions, $by, $needs): Role|Refusal {
            $this->lock();
            $refused = $this->refusalOfActing($by);
            if ($refused !== null) {
                return $refused;
            }
            $stored = $this->grants->inUse()->whereKey($role->id)->first();
            if ($stored === null) {
                return StandardRefusals::notFound();
            }
            $carried = $this->grants->listPermissionsByRole([$stored])[$stored->id] ?? [];
            if (! $by->isSystem() && $permissions !== null && in_array(Permission::SystemGlobalAdmin, $permissions, true)
                && array_filter($permissions, static fn (Permission $permission): bool => ! in_array($permission, [Permission::SystemGlobalAdmin, Permission::SystemCallerAddressState, Permission::SystemSignInPass], true)) !== []) {
                return new Refusal(RefusalCode::RoleHasAllPermissions, 'This role has all permissions, so it can\'t be given others one by one.', 'A role that holds system.globalAdmin, which gives every permission, lists beside it only the two marks of a frontend\'s key (D295).');
            }
            $responsible = $this->responsible->of($by);
            if ($responsible !== null && PermissionSetRules::raises($carried, $permissions)
                && $this->grants->inDate()->where('person_id', $responsible->id)->where('role_id', $stored->id)->exists()) {
                return new Refusal(RefusalCode::OwnRoles, 'Nobody can raise the permissions of a role they have. Another system admin can.', 'The change adds a permission to a role the caller holds.');
            }
            if ($permissions !== null && in_array(Permission::SystemGlobalAdmin, $carried, true)
                && ! in_array(Permission::SystemGlobalAdmin, $permissions, true)
                && $this->wouldLeaveNoSystemAdmin(null, $stored->id)) {
                return self::lastSystemAdmin();
            }
            $needed = $needs === null ? null : $this->needs->inUse($needs, true);
            if ($needed instanceof Refusal) {
                return $needed;
            }
            if ($name !== null) {
                $stored->name = $name;
            }
            $listChanged = false;
            if ($permissions !== null) {
                $wanted = array_map(static fn (Permission $permission): string => $permission->value, $permissions);
                foreach (RolePermission::query()->where('role_id', $stored->id)->orderBy('id')->get() as $row) {
                    if (! in_array($row->permission, $wanted, true)) {
                        $row->delete();
                        $listChanged = true;
                    }
                }
                foreach ($permissions as $permission) {
                    if (! in_array($permission, $carried, true)) {
                        (new RolePermission(['role_id' => $stored->id, 'permission' => $permission->value]))->save();
                        $listChanged = true;
                    }
                }
            }
            if ($needed !== null && $this->setNeeds($stored, $needed)) {
                $listChanged = true;
            }
            if ($listChanged && ! $stored->isDirty()) {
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
        return $this->connections->connection()->transaction(function () use ($role, $by): true|Refusal {
            $this->lock();
            $refused = $this->refusalOfActing($by);
            if ($refused !== null) {
                return $refused;
            }
            $stored = $this->grants->inUse()->whereKey($role->id)->first();
            if ($stored === null) {
                return StandardRefusals::notFound();
            }
            if ($stored->starting_key !== null && in_array($stored->starting_key, array_map(StartingRoles::keyOf(...), StartingRoles::TOLD), true)) {
                return new Refusal(RefusalCode::NoticesGoToRole, 'The system sends notifications to this role, so it cannot be deleted. Its holdings can be ended.', 'A starting role that notices are sent to is never retired (R211).');
            }
            if ($this->grants->inDate()->where('role_id', $stored->id)->exists()) {
                return new Refusal(RefusalCode::RoleStillHeld, 'Someone still has this role. End each holding first.', 'The role is still given to someone; end every holding of it before it is retired.');
            }
            $stored->retired_at = CarbonImmutable::instance($this->clock->now())->utc();
            $stored->save();
            $this->memo->forget();

            return true;
        });
    }

    /**
     * Set what a role needs, whole: each row it no longer needs removed, each new one added, through the
     * audited model, so the change is in the role's trail.
     *
     * @param  Role  $role  The role, as stored and locked.
     * @param  list<Certification>  $needed  What it needs from now.
     * @return bool Whether anything changed.
     */
    private function setNeeds(Role $role, array $needed): bool
    {
        $wanted = array_map(static fn (Certification $certification): int => $certification->id, $needed);
        $changed = false;
        $kept = [];
        foreach (RoleNeededCertification::query()->where('role_id', $role->id)->orderBy('id')->get() as $row) {
            if (in_array($row->certification_id, $wanted, true)) {
                $kept[] = $row->certification_id;

                continue;
            }
            $row->delete();
            $changed = true;
        }
        foreach ($wanted as $certificationKey) {
            if (! in_array($certificationKey, $kept, true)) {
                (new RoleNeededCertification(['role_id' => $role->id, 'certification_id' => $certificationKey]))->save();
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * A role in use, by its public id: null for one retired, one never made, or an id of the wrong shape.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Role
    {
        if (! PublicId::isWellFormed($publicId)) {
            return null;
        }

        return $this->grants->inUse()->where('public_id', $publicId)->first();
    }

    /**
     * The first role in use that holds a permission by name, oldest first.
     *
     * @param  Permission  $permission  The permission.
     */
    public function firstCarrying(Permission $permission): ?Role
    {
        return $this->grants->inUse()
            ->whereIn('id', RolePermission::query()->where('permission', $permission->value)->select('role_id'))
            ->orderBy('id')->first();
    }

    /**
     * One page of the roles in use, oldest first.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Role>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery();

        /** @var Page<Role>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * A role's neighbors in the list of roles, read from the same query as a page of it ({@see self::page()}):
     * the roles on either side of it, its place and the total.
     *
     * @param  Role  $role  The role, in use.
     * @return Neighbors<Role>
     */
    public function neighbors(Role $role): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery();

        /** @var Neighbors<Role> */
        return $this->pager->neighbors($query, $role);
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
        if (! $this->locks->acquireForTransaction(self::LOCK, self::LOCK_WAIT)) {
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
        return $this->grants->lastingSystemAdmins() !== []
            && $this->grants->lastingSystemAdmins($exceptGrantKey, $exceptRoleKey) === [];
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
            $by->person !== null => $this->grants->of($by->person->id)->isGrantedByRole(Permission::SystemGlobalAdmin),
            $by->key !== null => in_array(Permission::SystemGlobalAdmin, $this->keys->listGrantedPermissions($by->key->publicId()), true),
            default => true,
        };
        if ($holds) {
            return null;
        }

        return StandardRefusals::permissionMissing(Permission::SystemGlobalAdmin);
    }

    /**
     * The refusal of a change that would leave no system admin.
     */
    public static function lastSystemAdmin(): Refusal
    {
        return new Refusal(RefusalCode::LastSystemAdmin, 'This would leave nobody who can give roles. Make someone else a system admin first.', 'The change would leave nobody holding system.globalAdmin through a holding with no end.');
    }

    /**
     * The list of roles, the one query a page of it and a role's neighbors in it read: the roles in use, the
     * oldest first. The id is the order, so it is total and never null.
     *
     * @return Builder<Role>
     */
    private function listQuery(): Builder
    {
        return $this->grants->inUse()->orderBy('id');
    }
}
