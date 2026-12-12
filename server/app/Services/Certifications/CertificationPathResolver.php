<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\PathRecordResolver;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;

/**
 * Resolves `certificationId` or `certificationHoldingId` in a path (docs/design.md SEC-10, CERT-1,
 * CERT-6): a certification, deleted or not, so a deleted one is still read and deleting it again answers
 * as the first time did; or a holding, revoked or not. Whether the caller may reach it is the permission
 * function's, asked next: an area's steward is answered not found for one outside their area, and a
 * member for a holding that is not theirs.
 */
final readonly class CertificationPathResolver implements PathRecordResolver
{
    /**
     * @param  Certifications  $certifications  The certifications.
     * @param  CertificationHoldings  $holdings  The holdings.
     * @param  string  $parameter  Which of the two this resolver resolves: `certificationId` or `certificationHoldingId`.
     */
    public function __construct(
        private Certifications $certifications,
        private CertificationHoldings $holdings,
        private string $parameter,
    ) {}

    /**
     * The record an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     *
     * @throws \LogicException For a parameter that is neither, which the service provider never registers.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): Certification|CertificationHolding|null
    {
        return match ($this->parameter) {
            'certificationId' => $this->certifications->record($value),
            'certificationHoldingId' => $this->holdings->record($value),
            default => throw new \LogicException("No record of certifications is named by {$this->parameter}."),
        };
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
