<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Permission;

/**
 * What a role says (docs/design.md PRM-1, PRM-3): its name and the permissions it holds, one by one, each for
 * every record.
 */
final readonly class RoleDefinition
{
    /**
     * @param  string  $name  What people call it.
     * @param  list<Permission>  $permissions  The permissions it holds, each one a role may hold.
     *
     * @throws \InvalidArgumentException When a permission is one no role may hold, a mine key or one built in.
     */
    public function __construct(
        public string $name,
        public array $permissions,
    ) {
        foreach ($permissions as $permission) {
            if (! $permission->isGrantable()) {
                throw new \InvalidArgumentException("{$permission->value} is built in: a relationship or good standing gives it, and no role holds it.");
            }
        }
    }

    /**
     * The permissions the role gives, in the catalogue's order.
     *
     * @return list<Permission>
     */
    public function listGrantedPermissions(): array
    {
        return GrantedPermissions::listGrantedBy($this->permissions);
    }
}
