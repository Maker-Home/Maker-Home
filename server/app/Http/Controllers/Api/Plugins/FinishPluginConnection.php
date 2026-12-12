<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Http\Requests\Plugins\FinishPluginConnectionRequest;
use App\Http\Resources\Plugins\Plugin;
use App\Http\Resources\Plugins\PluginResources;
use App\Services\Integrations\PluginConnections;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Finish connecting a plugin by OAuth (docs/design.md INT-17, D127): with what the company sent back to
 * the return address. The state is taken back once, and must be this plugin's and this caller's, within
 * its ten minutes; the plugin then exchanges the code for tokens and keeps them as secrets. Connecting is a
 * change of the plugin's keys, told to the board. It answers the plugin's page.
 */
final readonly class FinishPluginConnection
{
    /**
     * @param  PluginConnections  $connections  Finishes the connection.
     * @param  PluginResources  $resources  Makes the answer.
     */
    public function __construct(
        private PluginConnections $connections,
        private PluginResources $resources,
    ) {}

    /**
     * Finish it.
     *
     * @param  FinishPluginConnectionRequest  $request  What came back.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return Plugin|Refusal A refusal with code `connectionStateRefused` for a state that does not hold,
     *                        `unavailable` when the company refused the code.
     */
    public function __invoke(FinishPluginConnectionRequest $request, InstalledPlugin $pluginId): Plugin|Refusal
    {
        $caller = Caller::of($request);
        $finished = $this->connections->finish($pluginId, ConnectPlugin::callerKey($caller), $request->state(), $request->code(), $request->fields());
        if ($finished instanceof Refusal) {
            return $finished;
        }

        return $this->resources->one($pluginId, $caller) ?? $this->resources->changed($pluginId);
    }
}
