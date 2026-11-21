<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Enums\Catalogue\Permission;

/**
 * A permission a holding's certification gives its holder (docs/design.md PRM-3, PRM-8), with its summary:
 * the permission's short words for a member, which a holder reads on their profile. The whole meaning is
 * the catalogue's list's, written for admins.
 */
final readonly class CarriedPermission
{
    /**
     * @param  Permission  $permission  The permission.
     * @param  string  $summary  What it allows, in the permission's short words for a member.
     */
    public function __construct(
        public Permission $permission,
        public string $summary,
    ) {}

    /**
     * The answer for a permission carried.
     *
     * @param  Permission  $permission  The permission.
     */
    public static function of(Permission $permission): self
    {
        return new self($permission, $permission->summary());
    }
}
