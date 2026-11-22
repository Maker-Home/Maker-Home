<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\System;

use App\Models\System\OrganizationLogo;
use App\Services\System\OrganizationLogos;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * Read the organization's logo, as the file (docs/design.md OPS-9, SEC-17, SEC-62): a logo is public, so
 * it is given to anyone who names it, the sign-in pages' visitor included. A logo since replaced or removed
 * is not found, as one that never was. Its bytes never change under its id.
 */
final readonly class ReadOrganizationLogo
{
    /**
     * @param  OrganizationLogos  $logos  Gives the logo.
     */
    public function __construct(private OrganizationLogos $logos) {}

    /**
     * The logo.
     *
     * @param  OrganizationLogo  $organizationLogoId  The logo the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the logo's file is gone;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(OrganizationLogo $organizationLogoId): StoredFileDownload|Refusal
    {
        return $this->logos->download($organizationLogoId);
    }
}
