<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Permissions\Role as RoleRecord;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A role, as the API gives it (PRM-3, PRM-7): a named set of permissions given to an admin,
 * with the certifications it needs.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Shop steward', 'permissions' => ['access.tool.view', 'access.tool.edit'], 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class Role
{
    /**
     * @param  PublicId  $id  The role's id.
     * @param  string  $name  What people call it.
     * @param  list<Permission>  $permissions  The permissions it holds, each for every record.
     * @param  list<NeededCertification>  $needsCertifications  The certifications it needs, in the order they were made: a holding of it counts only while each counts for its holder (PRM-7). A role that carries the global admin permission keeps working past a lapse.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it was last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        #[AtMost(Permission::class)] public array $permissions,
        #[AtMost(RoleRecord::MOST_NEEDED_CERTIFICATIONS)] public array $needsCertifications,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a role.
     *
     * @param  RoleRecord  $role  The role, saved.
     * @param  list<Permission>  $permissions  The permissions it holds.
     * @param  list<Certification>  $needs  The certifications it needs.
     */
    public static function of(RoleRecord $role, array $permissions, array $needs): self
    {
        return new self($role->publicId(), $role->name, $permissions, array_map(NeededCertification::of(...), $needs), $role->created_at, $role->updated_at);
    }
}
