<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Http\Requests\Plugins\ChangePluginStateRequest;
use App\Http\Resources\Plugins\Plugin;
use App\Http\Resources\Plugins\PluginAnswers;
use App\Services\Integrations\PluginAdministration;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Enable a plugin, wind it down or switch it off (docs/design.md INT-12, INT-15, SEC-25, R213). Whether
 * it fits is asked only of in use: one built for another version of its interface, changed since an admin
 * accepted it or held back on a developer's machine is refused in use alone, and so is one while a setting
 * its manifest marks as needed is unset, the refusal naming each. Closing, history only and
 * off are each refused while a setting still sends work to it, such as the transport email or alerts go
 * by, and off is also refused while calls for it still wait to be processed or people's chat accounts are
 * tied at it. A plugin that does not fit is handed to nothing, so none of these is asked of it, but for
 * one that does not fit only because an update waits, which closing and history only accept. Two changes
 * of state go one after the other. Its first change makes its record, so enabling it is in the audit
 * trail. The operation asks for a standing reauthentication.
 */
final readonly class ChangePluginState
{
    /**
     * @param  PluginAdministration  $administration  Makes the change.
     * @param  PluginAnswers  $answers  Makes the answer.
     */
    public function __construct(
        private PluginAdministration $administration,
        private PluginAnswers $answers,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangePluginStateRequest  $request  The state.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return Plugin|Refusal A refusal with code `interfaceVersionMismatch`, `settingsNeeded` or `stillDependedOn`.
     */
    public function __invoke(ChangePluginStateRequest $request, InstalledPlugin $pluginId): Plugin|Refusal
    {
        $changed = $this->administration->changeState($pluginId, $request->state());

        return $changed instanceof Refusal ? $changed : $this->answers->changed($changed);
    }
}
