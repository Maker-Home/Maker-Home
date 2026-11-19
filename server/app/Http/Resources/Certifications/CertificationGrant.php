<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Contract\StringFormat;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Certifications\CertificationGrant as GrantRecord;
use App\Support\Contract\Format;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * One grant of a certification under a holding, as the API gives it (docs/design.md CERT-4, CERT-7,
 * CERT-13, CERT-3): how it was made, by whom, its note, when, the first day of the period it gives, and the
 * class it came from. Grants are only ever added to.
 */
final readonly class CertificationGrant
{
    /**
     * @param  PublicId  $id  The grant's id.
     * @param  GrantMethod  $method  How it was made.
     * @param  ?PersonSummary  $grantedBy  Who granted it; null where nobody on record did, as for an import, or the caller may not see that person's name.
     * @param  ?PublicId  $grantedByIntegrationKeyId  The integration key that granted it, where a key did; null otherwise. Given only to a caller who may see integration keys.
     * @param  ?string  $note  What whoever granted it wrote, such as what the check covered; null for none.
     * @param  \DateTimeInterface  $grantedAt  When it was made.
     * @param  string  $periodStartsOn  The first day of the period it gives: the day it was made, or for a renewal the day after the period before it ends, early or late.
     * @param  ?CertificationSourceEvent  $sourceEvent  The class it came from, for one granted by completing a class; null for any other.
     */
    public function __construct(
        public PublicId $id,
        public GrantMethod $method,
        public ?PersonSummary $grantedBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $grantedByIntegrationKeyId,
        public ?string $note,
        public \DateTimeInterface $grantedAt,
        #[Format(StringFormat::Date)] public string $periodStartsOn,
        public ?CertificationSourceEvent $sourceEvent,
    ) {}

    /**
     * The answer for a grant.
     *
     * @param  GrantRecord  $grant  The grant.
     * @param  ?PersonSummary  $grantedBy  Who granted it, where the caller may see their name; null otherwise.
     * @param  ?PublicId  $grantedByKey  The integration key that granted it; null where none did.
     * @param  ?CertificationSourceEvent  $sourceEvent  The class it came from; null for none.
     */
    public static function of(GrantRecord $grant, ?PersonSummary $grantedBy, ?PublicId $grantedByKey, ?CertificationSourceEvent $sourceEvent): self
    {
        return new self($grant->publicId(), $grant->method, $grantedBy, $grantedByKey, $grant->note, $grant->granted_at, $grant->period_starts_on, $sourceEvent);
    }
}
