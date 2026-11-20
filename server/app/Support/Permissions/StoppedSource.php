<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Certifications\CertificationHolding;

/**
 * A holding of a certification that no longer counts, with what it would give of one permission were it
 * counting (docs/design.md CERT-6, CERT-9, PRM-8): the source a refusal for that missing permission names.
 */
final readonly class StoppedSource
{
    /**
     * @param  CertificationHolding  $holding  The holding, with its certification read: the record a caller is asked of before its name is told.
     * @param  bool  $revoked  Whether it was revoked; otherwise it has expired or lapsed.
     * @param  list<PermissionGiving>  $givings  What it would give of the permission, everywhere or under each of its limits.
     */
    public function __construct(
        public CertificationHolding $holding,
        public bool $revoked,
        public array $givings,
    ) {}
}
