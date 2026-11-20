<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Certifications\Certification;
use App\Models\Permissions\Role;

/**
 * One source that gives a person a permission only under a limit (docs/design.md PRM-5): a role held
 * with a limit, or a certification whose permissions reach its area or its course. It carries the limit,
 * so the permission reaches only what is under it; the source, a role or a certification; and the
 * holding, so a use under this limit stamps this holding alone (PRM-8).
 */
final readonly class LimitedGiving
{
    /**
     * @param  HoldingLimit  $limit  The limit.
     * @param  Role|Certification  $source  The role or the certification held.
     * @param  HoldingRef  $ref  The holding.
     */
    public function __construct(
        public HoldingLimit $limit,
        public Role|Certification $source,
        public HoldingRef $ref,
    ) {}
}
