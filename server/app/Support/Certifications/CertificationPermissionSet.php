<?php

declare(strict_types=1);

namespace App\Support\Certifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Permissions\GivenWithin;
use App\Support\Permissions\AreaLevels;

/**
 * What a certification is set to carry, whole (docs/design.md PRM-3, PRM-5): a level in each area, the
 * permissions that stand apart, and where they reach.
 */
final readonly class CertificationPermissionSet
{
    /**
     * @param  AreaLevels  $levels  Its level in each area.
     * @param  list<Permission>  $permissionsApart  The permissions apart, each one that stands apart, in the catalogue's order.
     * @param  GivenWithin  $within  Where they reach: everywhere, its area or its course.
     */
    public function __construct(
        public AreaLevels $levels,
        public array $permissionsApart,
        public GivenWithin $within,
    ) {}
}
