<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Permissions\Role;

/**
 * One role that gives a person a permission through a limited holding (docs/design.md PRM-5): the role,
 * the limit its holding carries, so the permission reaches only what is under that limit, and the
 * holding's row key, so a use under this limit stamps this holding alone (PRM-8).
 */
final readonly class LimitedGiving
{
    /**
     * @param  HoldingLimit  $limit  The holding's limit.
     * @param  Role  $role  The role held.
     * @param  int  $grantKey  The holding's row key.
     */
    public function __construct(
        public HoldingLimit $limit,
        public Role $role,
        public int $grantKey,
    ) {}
}
