<?php

declare(strict_types=1);

namespace App\Support\Integrations;

/**
 * A provider folder that was read (docs/design.md INT-2, INT-12): its manifest, and why it does not fit
 * the contracts this server has, if it does not.
 */
final readonly class FoundProvider
{
    /**
     * @param  ProviderManifest  $manifest  Its manifest.
     * @param  ?string  $unfit  Why it does not fit, for an admin; null when it fits.
     */
    public function __construct(
        public ProviderManifest $manifest,
        public ?string $unfit,
    ) {}
}
