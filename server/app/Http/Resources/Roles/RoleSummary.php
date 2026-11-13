<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Models\Permissions\Role as RoleRecord;
use App\Support\PublicId;

/**
 * Enough of a role to name it (docs/design.md PRM-3).
 */
final readonly class RoleSummary
{
    /**
     * @param  PublicId  $id  The role's id.
     * @param  string  $name  What people call it.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The answer for a role.
     *
     * @param  RoleRecord  $role  The role.
     */
    public static function of(RoleRecord $role): self
    {
        return new self($role->publicId(), $role->name);
    }
}
