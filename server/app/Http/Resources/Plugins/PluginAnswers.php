<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Services\Integrations\PluginFaults;
use App\Services\Integrations\PluginSettingValues;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\IncomingWebhookAddresses;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Makes the answer for installed plugins (docs/design.md INT-2, INT-6, INT-9): each with its settings
 * as an admin may see them, its address for incoming calls and its recent faults.
 */
final readonly class PluginAnswers
{
    /**
     * @param  PluginSettingValues  $settings  The settings as an admin may see them.
     * @param  IncomingWebhookAddresses  $addresses  Each plugin's address for incoming calls.
     * @param  PluginFaults  $faults  The recent faults.
     */
    public function __construct(
        private PluginSettingValues $settings,
        private IncomingWebhookAddresses $addresses,
        private PluginFaults $faults,
    ) {}

    /**
     * The answer for one plugin.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return Plugin|Refusal A refusal with code `notFound` should no answer be made for it.
     */
    public function one(InstalledPlugin $plugin): Plugin|Refusal
    {
        return $this->many([$plugin])[0] ?? StandardRefusals::notFound();
    }

    /**
     * The answers for some plugins.
     *
     * @param  list<InstalledPlugin>  $plugins  The plugins.
     * @return list<Plugin>
     */
    public function many(array $plugins): array
    {
        $counts = $this->faults->recentCounts();
        $answers = [];
        foreach ($plugins as $plugin) {
            $answers[] = Plugin::of($plugin, $plugin->manifest->capability->listed(), $this->settings->views($plugin), $this->addresses->of($plugin), $counts[$plugin->recordId ?? 0] ?? 0);
        }

        return $answers;
    }
}
