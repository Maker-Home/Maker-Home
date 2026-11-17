<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Enums\Certifications\GrantMethod;
use App\Enums\Contract\StringFormat;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Certifications\CertificationGrant as GrantRecord;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * One grant of a certification under a holding, as the API gives it (docs/design.md CERT-4, CERT-7,
 * CERT-13): how it was made, by whom, its note, when, and the first day of the period it gives. Grants are
 * only ever added to.
 */
final readonly class CertificationGrant
{
    /**
     * @param  PublicId  $id  The grant's id.
     * @param  GrantMethod  $method  How it was made.
     * @param  ?PersonSummary  $grantedBy  Who granted it; null where nobody on record did, as for an import, or the caller may not see that person's name.
     * @param  ?string  $note  What whoever granted it wrote, such as what the check covered; null for none.
     * @param  \DateTimeInterface  $grantedAt  When it was made.
     * @param  string  $periodStartsOn  The first day of the period it gives: the day it was made, or for a renewal the day after the period before it ends, early or late.
     */
    public function __construct(
        public PublicId $id,
        public GrantMethod $method,
        public ?PersonSummary $grantedBy,
        public ?string $note,
        public \DateTimeInterface $grantedAt,
        #[Format(StringFormat::Date)] public string $periodStartsOn,
    ) {}

    /**
     * The answer for a grant.
     *
     * @param  GrantRecord  $grant  The grant.
     * @param  ?PersonSummary  $grantedBy  Who granted it, where the caller may see their name; null otherwise.
     */
    public static function of(GrantRecord $grant, ?PersonSummary $grantedBy): self
    {
        return new self($grant->publicId(), $grant->method, $grantedBy, $grant->note, $grant->granted_at, $grant->period_starts_on);
    }
}
