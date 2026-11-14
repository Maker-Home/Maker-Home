<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;

/**
 * What one person's roles give them now (docs/design.md PRM-4, PRM-5, PRM-8): each permission with the
 * roles that give it, and the roles they hold. A person holds several roles and has the most any gives.
 *
 * A limited holding is kept apart (PRM-5). It gives only the permissions of its role that may be limited
 * to its kind, each listed under the limit with the role, reaching only what is under that limit, and
 * nothing else of its role: it never counts as the role held. A permission a holding with no limit gives
 * as well is held everywhere, and its limits no longer matter.
 */
final readonly class PersonHoldings
{
    /**
     * @param  array<string, list<Role>>  $given  Permission key to the roles that give it everywhere, in the catalogue's order.
     * @param  list<Role>  $roles  The roles the person holds, oldest first, by any holding that gives something,
     *                             limited or not: what asks whether the person holds a role at all, such as
     *                             whether a second factor must be set up.
     * @param  array<string, list<LimitedGiving>>  $limited  Permission key to the limited holdings that give it only under their limit,
     *                                                       for a permission no holding gives everywhere, in the catalogue's order.
     * @param  array<int, list<int>>  $whole  Role row key to the row keys of the person's holdings of it with no
     *                                        limit, the holdings that count as the role held.
     */
    public function __construct(
        public array $given,
        public array $roles,
        public array $limited = [],
        public array $whole = [],
    ) {}

    /**
     * Nothing held.
     */
    public static function none(): self
    {
        return new self([], []);
    }

    /**
     * Whether a role gives the permission everywhere.
     *
     * @param  Permission  $permission  The permission.
     */
    public function gives(Permission $permission): bool
    {
        return isset($this->given[$permission->value]);
    }

    /**
     * The roles that give the permission everywhere.
     *
     * @param  Permission  $permission  The permission.
     * @return list<Role>
     */
    public function rolesGiving(Permission $permission): array
    {
        return $this->given[$permission->value] ?? [];
    }

    /**
     * The row keys of the holdings that give the permission everywhere, the ones a use of it stamps.
     *
     * @param  Permission  $permission  The permission.
     * @return list<int>
     */
    public function holdingsGiving(Permission $permission): array
    {
        return $this->holdingsOf($this->rolesGiving($permission));
    }

    /**
     * The row keys of the person's holdings with no limit of some roles.
     *
     * @param  list<Role>  $roles  The roles.
     * @return list<int>
     */
    public function holdingsOf(array $roles): array
    {
        $keys = [];
        foreach ($roles as $role) {
            array_push($keys, ...($this->whole[$role->id] ?? []));
        }

        return array_values(array_unique($keys));
    }

    /**
     * The limited holdings that give the permission only under their limits: none where a role gives it
     * everywhere.
     *
     * @param  Permission  $permission  The permission.
     * @return list<LimitedGiving>
     */
    public function givesWithin(Permission $permission): array
    {
        return $this->limited[$permission->value] ?? [];
    }

    /**
     * The roles held by a holding with no limit, which count as the role held: a record given to a role
     * is reached through these alone.
     *
     * @return list<Role>
     */
    public function rolesHeldWhole(): array
    {
        return array_values(array_filter($this->roles, fn (Role $role): bool => isset($this->whole[$role->id])));
    }

    /**
     * The row keys of the roles held.
     *
     * @return list<int>
     */
    public function roleKeys(): array
    {
        return array_map(static fn (Role $role): int => $role->id, $this->roles);
    }
}
