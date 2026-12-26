<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Enums\Certifications\GrantMethod;
use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Models\Certifications\CertificationGrant as GrantRecord;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * One grant of a certification under a holding, as the API gives it (CERT-4, CERT-7,
 * CERT-13, CERT-3, CERT-15): how it was made, by whom, its note, when, the first day of the period it gives,
 * the session it came from, and the requirements a grant by hand was made past. Grants are only ever added to.
 */
#[Example(['id' => 'Bs5kD8tL', 'method' => 'session', 'note' => 'Cut the test piece on the CNC router.', 'grantedAt' => '2030-01-15T14:05:00Z', 'periodStartsOn' => '2030-01-15'])]
final readonly class CertificationGrant
{
    /**
     * @param  PublicId  $id  The grant's id.
     * @param  GrantMethod  $method  How it was made.
     * @param  ?Reference  $grantedBy  Who granted it; null where nobody on record did, as for an import, or the caller may not see that person's name.
     * @param  ?Reference  $grantedByIntegrationKey  The integration key that granted it, where a key did; null otherwise.
     * @param  ?string  $note  What whoever granted it wrote, such as what the check covered; null for none.
     * @param  \DateTimeInterface  $grantedAt  When it was made.
     * @param  string  $periodStartsOn  The first day of the period it gives: the day it was made, or for a renewal the day after the period before it ends, early or late.
     * @param  ?Reference  $sourceSession  The session it came from, by its title, a session's from its program, for one granted by completing a session; null for any other.
     * @param  ?list<UnmetRequirement>  $unmetRequirements  The requirements the person did not meet when it was granted by hand past them, as they stood; null for a grant made with every one met. Given only to the holder and to a caller who may grant this certification; null to anyone else.
     */
    public function __construct(
        public PublicId $id,
        public GrantMethod $method,
        #[References('person')] public ?Reference $grantedBy,
        #[References('integrationKey')] public ?Reference $grantedByIntegrationKey,
        public ?string $note,
        public \DateTimeInterface $grantedAt,
        #[Format(StringFormat::Date)] public string $periodStartsOn,
        #[References('session')] public ?Reference $sourceSession,
        /** @var ?list<UnmetRequirement> The requirements the person did not meet when it was granted by hand past them, as they stood; null for a grant made with every one met. Given only to the holder and to a caller who may grant this certification; null to anyone else. */
        public ?array $unmetRequirements,
    ) {}

    /**
     * The answer for a grant.
     *
     * @param  GrantRecord  $grant  The grant.
     * @param  ?Reference  $grantedBy  Who granted it, where the caller is signed in or is an integration key; null otherwise.
     * @param  ?Reference  $grantedByKey  The integration key that granted it; null where none did.
     * @param  ?Reference  $sourceSession  The class it came from; null for none.
     * @param  bool  $unmetShown  Whether the caller is given the requirements it was granted past: the holder, or a caller who may grant the certification.
     */
    public static function of(GrantRecord $grant, ?Reference $grantedBy, ?Reference $grantedByKey, ?Reference $sourceSession, bool $unmetShown): self
    {
        return new self($grant->publicId(), $grant->method, $grantedBy, $grantedByKey, $grant->note, $grant->granted_at, $grant->period_starts_on, $sourceSession, $grant->unmet_requirements === null || ! $unmetShown ? null : array_map(UnmetRequirement::of(...), $grant->unmet_requirements));
    }
}
