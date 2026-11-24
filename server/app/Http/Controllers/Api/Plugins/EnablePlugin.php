<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Enums\Integrations\PluginState;
use App\Http\Resources\Plugins\Plugin;
use App\Http\Resources\Plugins\PluginAnswers;
use App\Services\Integrations\PluginAdministration;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Enable a plugin, `POST /plugins/{pluginId}/enable` (docs/design.md INT-12, INT-15, SEC-25, R213). A plugin
 * is on or off, and nothing else is its state. Enabling asks that the plugin fits: one built for another
 * version of its interface is refused with `interfaceVersionMismatch`, and one a developer's machine holds
 * back with `realSystemInDevelopment`. It is refused with `settingsNeeded` while a setting its manifest marks
 * as needed is unset, the refusal naming each. Two changes of state go one after the other, and one that
 * waits past its time is refused with `unavailable`. Its first change makes its record, so enabling it is in
 * the audit trail. The operation asks for a standing reauthentication.
 */
final readonly class EnablePlugin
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
     * Enable it, and answer the plugin's page as its read gives the caller, with the same tag; to a caller shown
     * no page, its settings section alone.
     *
     * @param  Request  $request  The request, which carries no body.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return Plugin|Refusal A refusal with code `interfaceVersionMismatch`, `realSystemInDevelopment`, `settingsNeeded` or `unavailable`.
     */
    public function __invoke(Request $request, InstalledPlugin $pluginId): Plugin|Refusal
    {
        $changed = $this->administration->changeState($pluginId, PluginState::InUse);

        if ($changed instanceof Refusal) {
            return $changed;
        }
        $page = $this->answers->one($changed, Caller::of($request));

        return $page instanceof Refusal ? $this->answers->changed($changed) : $page;
    }
}
