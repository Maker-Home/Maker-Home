<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * The revocation of a holding of a certification, as the API gives it (CERT-9): when, by
 * whom and why.
 */
#[Example(['revokedAt' => '2030-05-04T18:30:00Z', 'reason' => 'Ran the CNC router unattended.'])]
final readonly class CertificationRevocation
{
    /**
     * @param  \DateTimeInterface  $revokedAt  When it was revoked, from which moment it counts nowhere.
     * @param  ?Reference  $revokedBy  Who revoked it; null where nobody on record did, or the caller may not see that person's name.
     * @param  ?Reference  $revokedByIntegrationKey  The integration key that revoked it, where a key did; null otherwise.
     * @param  string  $reason  Why, in the words of whoever revoked it.
     */
    public function __construct(
        public \DateTimeInterface $revokedAt,
        #[References('person')] public ?Reference $revokedBy,
        #[References('integrationKey')] public ?Reference $revokedByIntegrationKey,
        public string $reason,
    ) {}
}
