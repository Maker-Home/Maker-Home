<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\Integrations\PluginState;
use App\Support\Integrations\MissingPlugin;
use App\Support\Integrations\WaitingPlugin;

/**
 * What waits on an admin among the plugins (docs/design.md INT-12, INT-15, R220): each plugin an admin
 * gave a state it is handed in that the registry hands to nothing, because it does not fit or its folder
 * is missing, and each setting that sends work to a plugin that cannot take it. `mh plugins waiting` and
 * `readSystemStatus` both count with it, so the two never disagree. It changes nothing.
 */
final readonly class PluginsWaiting
{
    /**
     * @param  PluginRegistry  $registry  The installed plugins, and those whose folder is missing.
     * @param  PluginDependents  $dependents  The settings that send work to a plugin.
     */
    public function __construct(
        private PluginRegistry $registry,
        private PluginDependents $dependents,
    ) {}

    /**
     * The plugins in use that are handed to nothing: those that do not fit, in name order, then those
     * whose folder is missing, in name order.
     *
     * @return list<WaitingPlugin>
     */
    public function plugins(): array
    {
        $waiting = [];
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->unfit !== null && $plugin->state === PluginState::InUse) {
                $waiting[] = new WaitingPlugin($plugin->name(), $plugin->state, $plugin->unfit);
            }
        }
        foreach ($this->registry->missing() as $missing) {
            $waiting[] = new WaitingPlugin($missing->name, $missing->state, MissingPlugin::REASON);
        }

        return $waiting;
    }

    /**
     * Each setting whose stored value sends its work to a plugin that cannot take it now, with why.
     *
     * @return array<string, string> Why, by the setting's name, in name order.
     */
    public function settings(): array
    {
        return $this->dependents->strandedSettings();
    }
}
