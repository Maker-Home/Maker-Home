<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Plugins\ReadPlugin;
use App\Http\Resources\Plugins\Plugin;
use App\Http\Resources\Plugins\PluginResources;
use App\Models\Integrations\PluginRecord;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Integrations\InstalledPlugin;

/**
 * A plugin's page as its read gives it to the caller, built again under its record's row lock, for the check
 * of a write's `If-Match` (docs/design.md API-26, INT-4, INT-15): its record's row locked `FOR UPDATE` where it
 * has one, the plugin found again as it now stands, and what {@see ReadPlugin} answers. A caller without the
 * read's permission, or shown no section of the page, drew no version, and is asked no tag.
 */
final readonly class PluginRecordResource implements PathRecordResource
{
    /** The path parameter that names a plugin. */
    public const string PARAMETER = 'pluginId';

    /**
     * @param  PluginRegistry  $registry  Finds the plugin again once its record is locked.
     * @param  PluginResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private PluginRegistry $registry,
        private PluginResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the plugin's record, and answer its page as the read would; nothing where the read would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the plugin among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?Plugin
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof InstalledPlugin || ! $this->reads->isGrantedFor($caller, ReadPlugin::class, $named)) {
            return null;
        }
        if ($named->recordId !== null) {
            PluginRecord::query()->whereKey($named->recordId)->lockForUpdate()->first();
        }
        $plugin = $this->registry->find($named->id->value);

        return $plugin === null ? null : $this->resources->one($plugin, $caller);
    }
}
