<?php

declare(strict_types=1);

namespace App\Support\Certifications;

use App\Enums\Catalogue\Permission;

/**
 * What setting a certification's permissions would do, before it is saved (docs/design.md PRM-3, PRM-7):
 * how many hold it now, and what a holder would gain and lose.
 */
final readonly class CertificationPermissionsPreview
{
    /**
     * @param  int  $holdersNow  How many people hold it now in a state that counts.
     * @param  list<Permission>  $gained  The permissions a holder would gain, in the catalogue's order.
     * @param  list<Permission>  $lost  The permissions a holder would lose, in the catalogue's order.
     */
    public function __construct(
        public int $holdersNow,
        public array $gained,
        public array $lost,
    ) {}
}
