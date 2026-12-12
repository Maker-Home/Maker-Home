<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Resources\Plugins\Plugin;
use App\Http\Resources\Plugins\PluginResources;
use App\Services\Integrations\PluginConnections;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Disconnect a plugin connected by OAuth (docs/design.md INT-17, D127): it revokes its tokens at its
 * company and forgets them, which is a change of its keys, told to the board. The tokens are forgotten
 * even where the company cannot be reached. It answers the plugin's page.
 */
final readonly class DisconnectPlugin
{
    /**
     * @param  PluginConnections  $connections  Disconnects it.
     * @param  PluginResources  $resources  Makes the answer.
     */
    public function __construct(
        private PluginConnections $connections,
        private PluginResources $resources,
    ) {}

    /**
     * Disconnect it.
     *
     * @param  Request  $request  The request, which carries no body.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return Plugin|Refusal A refusal with code `notFound` for a plugin that does not connect so.
     */
    public function __invoke(Request $request, InstalledPlugin $pluginId): Plugin|Refusal
    {
        $done = $this->connections->disconnect($pluginId);
        if ($done instanceof Refusal && $done->code !== RefusalCode::Unavailable) {
            return $done;
        }

        return $this->resources->one($pluginId, Caller::of($request)) ?? $this->resources->changed($pluginId);
    }
}
