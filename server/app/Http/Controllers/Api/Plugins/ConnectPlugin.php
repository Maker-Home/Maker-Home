<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Http\Requests\Plugins\ConnectPluginRequest;
use App\Http\Resources\Plugins\PluginConnectionStart;
use App\Services\Integrations\PluginConnections;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Connect a plugin to its company by OAuth (docs/design.md INT-17): for a plugin that declares
 * `connectsWithOAuth`, in any state. It answers the company's address where the admin grants access, which
 * carries a state of one use, tied to the plugin and the caller for ten minutes. The admin is sent back
 * to the return address, and the frontend there finishes with finishPluginConnection. The operation asks
 * for a recent reauthentication, since the tokens it leads to write at the company.
 */
final readonly class ConnectPlugin
{
    /**
     * @param  PluginConnections  $connections  Starts the connection.
     */
    public function __construct(private PluginConnections $connections) {}

    /**
     * Start it.
     *
     * @param  ConnectPluginRequest  $request  The return address.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return PluginConnectionStart|Refusal A refusal with code `notFound` for a plugin that does not connect
     *                                       so, `settingsNeeded` while the settings it needs to ask are unset.
     */
    public function __invoke(ConnectPluginRequest $request, InstalledPlugin $pluginId): PluginConnectionStart|Refusal
    {
        $address = $this->connections->start($pluginId, self::callerKey(Caller::of($request)), $request->returnAddress());

        return $address instanceof Refusal ? $address : new PluginConnectionStart($address);
    }

    /**
     * Who a state is tied to: the person, or the key.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public static function callerKey(Caller $caller): string
    {
        return $caller->personId !== null ? 'person:'.$caller->personId->value : 'key:'.($caller->integrationKeyId === null ? '' : $caller->integrationKeyId->value);
    }
}
