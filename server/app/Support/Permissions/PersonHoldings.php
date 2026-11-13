<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;

/**
 * What one person's roles give them now (docs/design.md PRM-4, PRM-8): each permission with the roles
 * that give it, and the roles they hold. A person holds several roles and has the most any gives.
 */
final readonly class PersonHoldings
{
    /**
     * @param  array<string, list<Role>>  $given  Permission key to the roles that give it, in the catalogue's order.
     * @param  list<Role>  $roles  The roles the person holds, oldest first.
     */
    public function __construct(
        public array $given,
        public array $roles,
    ) {}

    /**
     * Nothing held.
     */
    public static function none(): self
    {
        return new self([], []);
    }

    /**
     * Whether a role gives the permission.
     *
     * @param  Permission  $permission  The permission.
     */
    public function gives(Permission $permission): bool
    {
        return isset($this->given[$permission->value]);
    }

    /**
     * The roles that give the permission.
     *
     * @param  Permission  $permission  The permission.
     * @return list<Role>
     */
    public function rolesGiving(Permission $permission): array
    {
        return $this->given[$permission->value] ?? [];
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
