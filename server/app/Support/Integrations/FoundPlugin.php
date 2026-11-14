<?php

declare(strict_types=1);

namespace App\Support\Integrations;

/**
 * A plugin folder that was read (docs/design.md INT-2, INT-12, SEC-25, OPS-6): its manifest, why it
 * does not fit the contracts this server has, if it does not, the fingerprint of its manifest, and
 * whether it is one of the development plugins.
 */
final readonly class FoundPlugin
{
    /**
     * @param  PluginManifest  $manifest  Its manifest.
     * @param  ?string  $unfit  Why it does not fit, for an admin; null when it fits.
     * @param  string  $manifestHash  The SHA-256 of its manifest's text, in hex.
     * @param  bool  $development  Whether it was found under the development plugins' folder.
     */
    public function __construct(
        public PluginManifest $manifest,
        public ?string $unfit,
        public string $manifestHash,
        public bool $development = false,
    ) {}
}
