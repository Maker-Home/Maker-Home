<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiPool;
use App\ApiClient\Capability;
use App\ApiClient\PluginList;
use App\ApiClient\Refusal;
use App\ApiClient\Setting;

/**
 * The names the settings screens show beside a setting's value where the value is an id (docs/design.md
 * OPS-16): a plugin's name for a setting whose value is a plugin's id (`pluginCapability`), read once per
 * page by listPlugins, and a destination's name for a setting whose value is a destination at the message
 * transport another setting names (`transportSetting`), read by listDestinations. A person who may not
 * make the call, or whom it refuses, is shown the id alone.
 */
final readonly class SettingReferences
{
    /** The page of plugins asked for, as large as a list gives. */
    private const int PAGE_SIZE = 200;

    /** The most pages of plugins read. */
    private const int MOST_PAGES = 5;

    /**
     * @param  ApiPool  $pool  The request's reads.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  TransportDestinations  $destinations  A transport's destinations, every page.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private TransportDestinations $destinations,
    ) {}

    /**
     * Every plugin the person may list, of a capability or of any, with its name and its capability.
     *
     * @param  ?Capability  $capability  Only plugins of this capability; null for every plugin.
     * @return ?array<string, array{name: string, capability: Capability|string|null}> By the plugin's id, in name order; null where the person may not list plugins or the list is refused.
     */
    public function plugins(?Capability $capability = null): ?array
    {
        if (! $this->access->mayCall('listPlugins')) {
            return null;
        }
        $plugins = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $listed = $this->pool->listPlugins($capability, null, $cursor, self::PAGE_SIZE)->answer();
            if (! $listed instanceof PluginList) {
                return null;
            }
            foreach ($listed->items as $plugin) {
                $plugins[$plugin->id] = ['name' => $plugin->name, 'capability' => $plugin->capability];
            }
            $cursor = $listed->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $plugins;
    }

    /**
     * The names of the destinations a message transport lists, for a person who may list them.
     *
     * @param  string  $pluginId  The message transport's id; empty for none.
     * @return ?array<string, string> Each destination's name, by its id; null where none is named, the person may not list destinations or the list is refused.
     */
    public function destinations(string $pluginId): ?array
    {
        if (trim($pluginId) === '' || ! $this->access->mayCall('listDestinations')) {
            return null;
        }
        $listed = $this->destinations->all(trim($pluginId));
        if ($listed instanceof Refusal) {
            return null;
        }
        $names = [];
        foreach ($listed['items'] as $destination) {
            $names[$destination->destination] = $destination->name;
        }

        return $names;
    }

    /**
     * What a setting's value is shown as where it is an id the screens can name: the plugin's name, or the
     * destination's name with its id after it; null where the value is no such id, is empty, or has no name
     * the person can be shown, so the value is shown as it is.
     *
     * @param  Setting  $setting  The setting.
     * @param  ?array<string, array{name: string, capability: Capability|string|null}>  $plugins  The plugins, by id, as {@see plugins()} gives them.
     * @param  ?array<string, string>  $destinations  The names of the destinations at the transport its transport setting names, as {@see destinations()} gives them.
     */
    public static function shownAs(Setting $setting, ?array $plugins, ?array $destinations): ?string
    {
        $value = is_string($setting->value) ? trim($setting->value) : '';
        if ($setting->secret || $value === '') {
            return null;
        }
        if ($setting->pluginCapability !== null) {
            return $plugins[$value]['name'] ?? null;
        }
        if ($setting->transportSetting !== null && isset($destinations[$value])) {
            return $destinations[$value].' ('.$value.')';
        }

        return null;
    }
}
