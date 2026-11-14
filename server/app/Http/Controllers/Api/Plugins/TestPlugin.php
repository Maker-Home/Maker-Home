<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Http\Resources\Plugins\PluginTestResult;
use App\Services\Integrations\PluginAdministration;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Run a plugin's test (docs/design.md ADM-4, INT-11, SEC-65): its own test against its outside system,
 * with the settings as saved, in any state. A plugin that does not fit, or that throws, times out or
 * answers nonsense, has not passed, and its fault is recorded. It takes an idempotency key, so a repeat
 * is answered with the first answer and the outside system is not called again.
 */
final readonly class TestPlugin
{
    /**
     * @param  PluginAdministration  $administration  Runs the test.
     */
    public function __construct(private PluginAdministration $administration) {}

    /**
     * Run it.
     *
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return PluginTestResult|Refusal A refusal with code `addressRefused` when an address in its settings
     *                                  may not be called.
     */
    public function __invoke(InstalledPlugin $pluginId): PluginTestResult|Refusal
    {
        $outcome = $this->administration->test($pluginId);

        return $outcome instanceof Refusal ? $outcome : PluginTestResult::of($outcome);
    }
}
