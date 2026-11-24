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
 * Disable a plugin, `POST /plugins/{pluginId}/disable` (docs/design.md INT-12, INT-15, SEC-25, R213). A
 * plugin is on or off, and nothing else is its state. Disabling is refused with `stillDependedOn` while
 * anything still depends on the plugin: a setting or a record that sends it work, something under way or not
 * settled, or something it keeps that would be lost; the message names each and what to change first. A
 * plugin that does not fit is handed to nothing, so disabling asks none of these of it. Two changes of state
 * go one after the other, and one that waits past its time is refused with `unavailable`. The operation asks
 * for a standing reauthentication.
 */
final readonly class DisablePlugin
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
     * Disable it, and answer the plugin's page as its read gives the caller, with the same tag; to a caller shown
     * no page, its settings section alone.
     *
     * @param  Request  $request  The request, which carries no body.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return Plugin|Refusal A refusal with code `stillDependedOn` or `unavailable`.
     */
    public function __invoke(Request $request, InstalledPlugin $pluginId): Plugin|Refusal
    {
        $changed = $this->administration->changeState($pluginId, PluginState::Off);

        if ($changed instanceof Refusal) {
            return $changed;
        }
        $page = $this->answers->one($changed, Caller::of($request));

        return $page instanceof Refusal ? $this->answers->changed($changed) : $page;
    }
}
