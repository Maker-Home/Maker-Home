<?php

declare(strict_types=1);

namespace App\Support\Integrations;

/**
 * A section of a plugin's page named in a path by its key (INT-6), with the plugin before it. Whether the
 * plugin has a section of the key that the caller may be shown is the operation's to answer.
 */
final readonly class PluginSectionInPath
{
    /**
     * @param  InstalledPlugin  $plugin  The plugin the path named before it.
     * @param  string  $key  The section's key.
     */
    public function __construct(
        public InstalledPlugin $plugin,
        public string $key,
    ) {}
}
