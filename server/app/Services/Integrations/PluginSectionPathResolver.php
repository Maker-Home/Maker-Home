<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\PathRecordResolver;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PluginSectionInPath;

/**
 * Resolves `sectionKey` in a path (INT-6, SEC-10): a key of a section of the plugin before it, a
 * lower-case letter, then letters and digits. A key of the wrong shape is not found. Whether the plugin has
 * such a section that the caller may be shown is the operation's to answer, since only the plugin knows its
 * sections.
 */
final readonly class PluginSectionPathResolver implements PathRecordResolver
{
    /** What a key is: a lower-case letter, then letters and digits. */
    public const string KEY_PATTERN = '^[a-z][A-Za-z0-9]{0,39}$';

    /** The most characters a key has. */
    public const int KEY_MAX_LENGTH = 40;

    /**
     * The section a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The plugin, which comes before it in the path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?PluginSectionInPath
    {
        $plugin = $resolvedBefore['pluginId'] ?? null;

        return $plugin instanceof InstalledPlugin && preg_match('/'.self::KEY_PATTERN.'/', $value) === 1 ? new PluginSectionInPath($plugin, $value) : null;
    }

    /**
     * The record it is a part of: the plugin before it.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'pluginId';
    }
}
