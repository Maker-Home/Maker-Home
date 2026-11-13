<?php

declare(strict_types=1);

namespace App\Support\Integrations;

/**
 * A provider folder that was read (docs/design.md INT-2, INT-12, SEC-25): its manifest, why it does not
 * fit the contracts this server has, if it does not, and the fingerprint of its manifest.
 */
final readonly class FoundProvider
{
    /**
     * @param  ProviderManifest  $manifest  Its manifest.
     * @param  ?string  $unfit  Why it does not fit, for an admin; null when it fits.
     * @param  string  $manifestHash  The SHA-256 of its manifest's text, in hex.
     */
    public function __construct(
        public ProviderManifest $manifest,
        public ?string $unfit,
        public string $manifestHash,
    ) {}
}
