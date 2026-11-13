<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role as RoleRecord;
use App\Support\PublicId;

/**
 * A role, as the API gives it (docs/design.md PRM-3): a named set of permissions given to an admin.
 */
final readonly class Role
{
    /**
     * @param  PublicId  $id  The role's id.
     * @param  string  $name  What people call it.
     * @param  RoleLevels  $levels  Its level in each area.
     * @param  list<Permission>  $permissionsApart  The permissions that stand apart from the levels and that this role carries.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it was last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public RoleLevels $levels,
        public array $permissionsApart,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a role.
     *
     * @param  RoleRecord  $role  The role, saved.
     * @param  list<Permission>  $permissionsApart  The permissions apart it carries.
     */
    public static function of(RoleRecord $role, array $permissionsApart): self
    {
        return new self($role->publicId(), $role->name, RoleLevels::of($role->levels()), $permissionsApart, $role->created_at, $role->updated_at);
    }
}
