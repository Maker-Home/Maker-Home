<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * The revocation of a holding of a certification, as the API gives it (docs/design.md CERT-9): when, by
 * whom and why.
 */
final readonly class CertificationRevocation
{
    /**
     * @param  \DateTimeInterface  $revokedAt  When it was revoked, from which moment it counts nowhere.
     * @param  ?PersonSummary  $revokedBy  Who revoked it; null where nobody on record did, or the caller may not see that person's name.
     * @param  ?PublicId  $revokedByIntegrationKeyId  The integration key that revoked it, where a key did; null otherwise. Given only to a caller who may see integration keys.
     * @param  string  $reason  Why, in the words of whoever revoked it.
     */
    public function __construct(
        public \DateTimeInterface $revokedAt,
        public ?PersonSummary $revokedBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $revokedByIntegrationKeyId,
        public string $reason,
    ) {}
}
