<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Http\Resources\Roles\PersonSummary;

/**
 * The revocation of a holding of a certification, as the API gives it (docs/design.md CERT-9): when, by
 * whom and why.
 */
final readonly class CertificationRevocation
{
    /**
     * @param  \DateTimeInterface  $revokedAt  When it was revoked, from which moment it counts nowhere.
     * @param  ?PersonSummary  $revokedBy  Who revoked it; null where nobody on record did, or the caller may not see that person's name.
     * @param  string  $reason  Why, in the words of whoever revoked it.
     */
    public function __construct(
        public \DateTimeInterface $revokedAt,
        public ?PersonSummary $revokedBy,
        public string $reason,
    ) {}
}
