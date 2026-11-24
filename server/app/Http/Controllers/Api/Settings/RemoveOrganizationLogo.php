<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Settings;

use App\Services\System\OrganizationLogos;
use App\Support\Refusal;

/**
 * Remove the organization's logo (docs/design.md OPS-9): its file, then its record, so every page shows the
 * organization's name in its place. Its address is not found from then on.
 */
final readonly class RemoveOrganizationLogo
{
    /**
     * @param  OrganizationLogos  $logos  Removes the logo.
     */
    public function __construct(private OrganizationLogos $logos) {}

    /**
     * Remove it.
     *
     * @return Refusal|null A refusal with code `notFound` where there is none; `unavailable` when another
     *                      change of the logo holds it too long.
     */
    public function __invoke(): ?Refusal
    {
        $removed = $this->logos->remove();

        return $removed instanceof Refusal ? $removed : null;
    }
}
