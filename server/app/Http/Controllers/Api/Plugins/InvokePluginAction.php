<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Contracts\Capabilities\PluginActionDone;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Plugins\InvokePluginActionRequest;
use App\Http\Resources\Plugins\PluginActionResult;
use App\Http\Resources\Plugins\PluginResources;
use App\Services\Integrations\PluginPages;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Press an action a plugin offers on its page (INT-6, SEC-17, SEC-25, SEC-59): an admin screen calls it
 * when a person presses one of the plugin's buttons or sends one of its forms. The one way an action
 * reaches a plugin.
 *
 * The core finds the action among the sections the caller may be shown, asks the permission the action
 * names, refuses one the plugin does not offer now, and checks each value by its field's type before the
 * plugin is called. The answer is the plugin's sentence and its page as it then stands. It takes an
 * idempotency key, so a repeat is answered with the first answer and the outside system is not called
 * again.
 */
final readonly class InvokePluginAction
{
    /**
     * @param  PluginPages  $pages  The plugin's page and its actions.
     * @param  PluginResources  $resources  The plugin's page after the act.
     */
    public function __construct(
        private PluginPages $pages,
        private PluginResources $resources,
    ) {}

    /**
     * Press it.
     *
     * @param  InvokePluginActionRequest  $request  The action and its values.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return PluginActionResult|Refusal A refusal with code `invalidArgument` for an action the caller is
     *                                    shown none of, or a value at fault, by field; `permissionMissing`
     *                                    naming the action's permission; `actionRefused` for one the plugin
     *                                    does not offer now, or refuses, in its words; `addressRefused` for
     *                                    an address that may not be called; `unavailable` for a fault.
     */
    public function __invoke(InvokePluginActionRequest $request, InstalledPlugin $pluginId): PluginActionResult|Refusal
    {
        $caller = Caller::of($request);
        $done = $this->pages->invoke($pluginId, $caller, $request->action(), $request->values());
        if (! $done instanceof PluginActionDone) {
            return $done;
        }
        $plugin = $this->resources->one($pluginId, $caller);

        return $plugin === null ? RecordPermissions::notPermitted($request, Permission::SystemPluginSettingView) : new PluginActionResult($done->message, $plugin);
    }
}
