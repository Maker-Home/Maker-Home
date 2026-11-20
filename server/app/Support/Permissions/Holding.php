<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Certifications\Certification;
use App\Models\Permissions\Role;

/**
 * One holding of a source of permissions, as the one loop over a person's holdings reads it
 * (docs/design.md PRM-4, PRM-5): the role or the certification held, the holding, and what it gives,
 * everywhere or under its limits.
 */
final readonly class Holding
{
    /**
     * @param  Role|Certification  $source  The role or the certification held.
     * @param  HoldingRef  $ref  The holding.
     * @param  list<PermissionGiving>  $givings  What it gives.
     * @param  bool  $countsAsRoleHeld  Whether it is a holding of a role with no limit, which counts as the
     *                                  role held; a certification never does.
     */
    public function __construct(
        public Role|Certification $source,
        public HoldingRef $ref,
        public array $givings,
        public bool $countsAsRoleHeld,
    ) {}
}
