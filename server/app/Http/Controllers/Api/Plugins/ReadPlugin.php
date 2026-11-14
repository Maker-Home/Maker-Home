<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Http\Resources\Plugins\Plugin;
use App\Http\Resources\Plugins\PluginAnswers;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Read one plugin (docs/design.md INT-2, INT-4, INT-6): its capability and interface version, the
 * abilities it declares, the settings it needs and whether each is set, and the least authority its key
 * needs at the outside system. A secret is never shown.
 */
final readonly class ReadPlugin
{
    /**
     * @param  PluginAnswers  $answers  Makes the answer.
     */
    public function __construct(private PluginAnswers $answers) {}

    /**
     * Read it.
     *
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return Plugin|Refusal A refusal with code `notFound` for one the API does not name.
     */
    public function __invoke(InstalledPlugin $pluginId): Plugin|Refusal
    {
        return $this->answers->one($pluginId);
    }
}
