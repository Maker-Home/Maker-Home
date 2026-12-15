<?php

declare(strict_types=1);

namespace App\Support\Certifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Permissions\GrantedWithin;

/**
 * What a certification is set to hold, whole (docs/design.md PRM-3, PRM-5): its permissions, one by one, and
 * where they reach.
 */
final readonly class CertificationPermissionSet
{
    /**
     * @param  list<Permission>  $permissions  The permissions, each one a role may hold, in the catalogue's order.
     * @param  GrantedWithin  $within  Where they reach: everywhere, its area or its program.
     */
    public function __construct(
        public array $permissions,
        public GrantedWithin $within,
    ) {}
}
