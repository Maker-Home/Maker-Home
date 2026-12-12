<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Http\Resources\Plugins\Plugin;
use App\Http\Resources\Plugins\PluginResources;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\MissingPlugin;

/**
 * The list of installed plugins as one caller is given it (docs/design.md INT-2, ADM-4, ADM-1, INT-15, R575,
 * SEC-6), which the list pages and a plugin's place in it is read from: every plugin whose folder is in place
 * and of which the caller may be shown something, and, to a caller who may see plugins' settings, each plugin
 * that is on whose files are missing, from its record alone and marked so; a list of one capability holds none
 * of these. In name order, one capability's or one state's when asked. A plugin's state is a part of its
 * settings, so a list asked for one state holds only plugins whose settings the caller may see. The list is
 * the folders, so it is held whole and worked out afresh at each read; nothing is kept.
 */
final readonly class PluginListing
{
    /**
     * @param  PluginRegistry  $registry  The installed plugins.
     * @param  PluginResources  $resources  What the caller may be shown of each.
     * @param  CursorPager  $pager  Finds a plugin's place in the list held whole.
     */
    public function __construct(
        private PluginRegistry $registry,
        private PluginResources $resources,
        private CursorPager $pager,
    ) {}

    /**
     * The whole list, as the caller is given it, in its order.
     *
     * @param  ?Capability  $capability  Only plugins of this capability; null for every one.
     * @param  ?PluginState  $state  Only plugins in this state; null for every one.
     * @param  Caller  $caller  Who is calling.
     * @return list<Plugin>
     */
    public function whole(?Capability $capability, ?PluginState $state, Caller $caller): array
    {
        $plugins = array_values(array_filter(
            $this->registry->installed(),
            static fn (InstalledPlugin $plugin): bool => ($capability === null || $plugin->manifest->capability === $capability)
                && ($state === null || $plugin->state === $state),
        ));
        if ($capability === null) {
            foreach ($this->registry->missing() as $missing) {
                if ($state === null || $missing->state === $state) {
                    $plugins[] = $missing;
                }
            }
            usort($plugins, static fn (InstalledPlugin|MissingPlugin $one, InstalledPlugin|MissingPlugin $other): int => strcmp(self::nameOf($one), self::nameOf($other)));
        }

        return $this->resources->many($plugins, $caller, $state !== null);
    }

    /**
     * Where a plugin stands in the list as the same filters keep it for the caller: the plugins on either side,
     * its place and the total, among the plugins that have a page. A plugin whose files are missing has none, so
     * it is never a neighbor and is not counted. A plugin the filters do not keep has no place. Null where the
     * caller may be shown nothing of the plugin, which reading it refuses.
     *
     * @param  InstalledPlugin  $plugin  The plugin, which the caller reached.
     * @param  ?Capability  $capability  Only plugins of this capability; null for every one.
     * @param  ?PluginState  $state  Only plugins in this state; null for every one.
     * @param  Caller  $caller  Who is calling.
     * @return ?Neighbors<Plugin>
     */
    public function neighbors(InstalledPlugin $plugin, ?Capability $capability, ?PluginState $state, Caller $caller): ?Neighbors
    {
        if ($this->resources->many([$plugin], $caller) === []) {
            return null;
        }
        $paged = array_values(array_filter($this->whole($capability, $state, $caller), static fn (Plugin $one): bool => ! $one->filesMissing));

        return $this->pager->heldNeighbors($paged, $plugin->id->value, static fn (Plugin $one): string => $one->id->value);
    }

    /**
     * A plugin's name: its manifest's, or the one its record keeps where its files are missing.
     *
     * @param  InstalledPlugin|MissingPlugin  $plugin  The plugin.
     */
    private static function nameOf(InstalledPlugin|MissingPlugin $plugin): string
    {
        return $plugin instanceof MissingPlugin ? $plugin->name : $plugin->name();
    }
}
