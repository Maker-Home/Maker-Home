<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Contracts\PathRecordResolver;
use App\Models\System\OrganizationLogo;

/**
 * Resolves `organizationLogoId` in a path (docs/design.md SEC-10, OPS-9): the organization's logo now, by
 * its public id, so a logo since replaced or removed is not found. Whether the caller may reach it is the
 * operation's to answer, asked next; the logo is public.
 */
final readonly class OrganizationLogoPathResolver implements PathRecordResolver
{
    /**
     * @param  OrganizationLogos  $logos  The logo.
     */
    public function __construct(private OrganizationLogos $logos) {}

    /**
     * The logo an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?OrganizationLogo
    {
        return $this->logos->find($value);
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
