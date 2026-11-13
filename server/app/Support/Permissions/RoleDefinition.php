<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Permission;

/**
 * What a role says (docs/design.md PRM-3): its name, its level in each area, and the permissions that
 * stand apart which it carries.
 */
final readonly class RoleDefinition
{
    /**
     * @param  string  $name  What people call it.
     * @param  AreaLevels  $levels  Its level in each area.
     * @param  list<Permission>  $permissionsApart  The permissions apart it carries, each one that stands apart.
     *
     * @throws \InvalidArgumentException When a permission given as apart sits at a level.
     */
    public function __construct(
        public string $name,
        public AreaLevels $levels,
        public array $permissionsApart,
    ) {
        foreach ($permissionsApart as $permission) {
            if (! LevelPermissions::standsApart($permission)) {
                throw new \InvalidArgumentException("{$permission->value} sits at a level, so a role holds it by its level and never by name.");
            }
        }
    }

    /**
     * The permissions the role gives, in the catalogue's order.
     *
     * @return list<Permission>
     */
    public function gives(): array
    {
        return LevelPermissions::givenBy($this->levels, $this->permissionsApart);
    }
}
