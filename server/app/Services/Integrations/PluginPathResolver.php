<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\PathRecordResolver;
use App\Support\Integrations\InstalledPlugin;

/**
 * Resolves `pluginId` in a path (docs/design.md SEC-10): an installed plugin, by its id. A plugin
 * whose folder is gone, like one that never was, is not found.
 */
final readonly class PluginPathResolver implements PathRecordResolver
{
    /**
     * @param  PluginRegistry  $registry  The installed plugins.
     */
    public function __construct(private PluginRegistry $registry) {}

    /**
     * The plugin an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?InstalledPlugin
    {
        if (preg_match('/^[0-9A-Za-z]{22}$/', $value) !== 1) {
            return null;
        }

        $plugin = $this->registry->find($value);

        return $plugin;
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function partOf(): ?string
    {
        return null;
    }
}
