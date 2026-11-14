<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;

/**
 * What one person's roles give them now (docs/design.md PRM-4, PRM-5, PRM-8): each permission with the
 * roles that give it, and the roles they hold. A person holds several roles and has the most any gives.
 *
 * A limited holding is kept apart (PRM-5). A permission its role gives that may be limited to its kind is
 * not merged into what the person holds everywhere: it is listed under the limit, with the role, and
 * reaches only what is under that limit. A permission a holding with no limit gives as well is held
 * everywhere, and its limits no longer matter. The role's other permissions are given by a limited
 * holding as by any other.
 */
final readonly class PersonHoldings
{
    /**
     * @param  array<string, list<Role>>  $given  Permission key to the roles that give it everywhere, in the catalogue's order.
     * @param  list<Role>  $roles  The roles the person holds, oldest first, by any holding.
     * @param  array<string, list<LimitedGiving>>  $limited  Permission key to the limited holdings that give it only under their limit,
     *                                                       for a permission no holding gives everywhere, in the catalogue's order.
     */
    public function __construct(
        public array $given,
        public array $roles,
        public array $limited = [],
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
     * The row keys of the roles held.
     *
     * @return list<int>
     */
    public function roleKeys(): array
    {
        return array_map(static fn (Role $role): int => $role->id, $this->roles);
    }
}
