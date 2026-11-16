<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Http\Requests\Plugins\ChangePluginSettingsRequest;
use App\Http\Resources\Plugins\Plugin;
use App\Http\Resources\Plugins\PluginAnswers;
use App\Services\Integrations\PluginAdministration;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Change a plugin's keys and settings (docs/design.md INT-6, SEC-4, SEC-65): only the settings its
 * manifest declares, each of its declared type; a null takes a value away. A secret is stored encrypted
 * and never shown again. An address is checked as it is saved, and again at every call. A change that
 * gives, changes or takes away a secret is told to the board afterwards. The setting of a plugin's dev mode
 * is decided by the site and not saved the other way: on a development site it stays on, in production it
 * stays off (D278). The operation asks for a standing
 * reauthentication.
 */
final readonly class ChangePluginSettings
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
     * Change them.
     *
     * @param  ChangePluginSettingsRequest  $request  The values.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return Plugin|Refusal A refusal with code `malformed` for a key the manifest does not declare or a
     *                        value of another type; `addressRefused` for an address that may not be called.
     */
    public function __invoke(ChangePluginSettingsRequest $request, InstalledPlugin $pluginId): Plugin|Refusal
    {
        $changed = $this->administration->changeSettings($pluginId, $request->values());

        return $changed instanceof Refusal ? $changed : $this->answers->changed($changed);
    }
}
