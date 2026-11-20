<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Certifications\Certification;

/**
 * One holding of a certification that counts now, of a certification in use that carries permissions,
 * with what it gives (docs/design.md PRM-3, PRM-5, CERT-6): the certifications part's answer to the
 * permissions part. What it gives is the certification's, the same for every holder.
 */
final readonly class CertificationSource
{
    /**
     * @param  int  $personKey  The holder's row key.
     * @param  int  $holdingKey  The holding's row key.
     * @param  Certification  $certification  The certification held.
     * @param  list<PermissionGiving>  $givings  What it gives; none where its limit's record is gone.
     */
    public function __construct(
        public int $personKey,
        public int $holdingKey,
        public Certification $certification,
        public array $givings,
    ) {}

    /**
     * The reference of the holding.
     */
    public function ref(): HoldingRef
    {
        return HoldingRef::certificationHolding($this->holdingKey);
    }
}
