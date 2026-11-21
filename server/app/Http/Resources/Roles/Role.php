<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Permissions\Role as RoleRecord;
use App\Support\PublicId;

/**
 * A role, as the API gives it (docs/design.md PRM-3, PRM-7): a named set of permissions given to an admin,
 * with the certifications it needs.
 */
final readonly class Role
{
    /**
     * @param  PublicId  $id  The role's id.
     * @param  string  $name  What people call it.
     * @param  RoleLevels  $levels  Its level in each area.
     * @param  list<Permission>  $permissionsApart  The permissions that stand apart from the levels and that this role carries.
     * @param  list<NeededCertification>  $needsCertifications  The certifications it needs, in the order they were made: a holding of it counts only while each counts for its holder (PRM-7). A role that carries the global admin permission keeps working past a lapse.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it was last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public RoleLevels $levels,
        public array $permissionsApart,
        public array $needsCertifications,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a role.
     *
     * @param  RoleRecord  $role  The role, saved.
     * @param  list<Permission>  $permissionsApart  The permissions apart it carries.
     * @param  list<Certification>  $needs  The certifications it needs.
     */
    public static function of(RoleRecord $role, array $permissionsApart, array $needs): self
    {
        return new self($role->publicId(), $role->name, RoleLevels::of($role->levels()), $permissionsApart, array_map(NeededCertification::of(...), $needs), $role->created_at, $role->updated_at);
    }
}
