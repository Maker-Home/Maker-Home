<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Plugins\Plugin;
use App\Http\Resources\Plugins\PluginResources;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read one plugin's page (docs/design.md INT-2, INT-4, INT-6, R575, SEC-6): its name and capability, and
 * the sections the caller may be shown, in order. Its settings section, with its state, the abilities it
 * declares, the settings it needs and whether each is set and the least authority its key needs, and the
 * lines it says of itself, are shown to a caller who may view plugins; what its capability's part adds,
 * such as an import source's lines and its runs, to a caller who holds that part's permission. A plugin
 * of which the caller may be shown nothing is refused, naming the permission to view plugins' settings. A
 * secret is never shown.
 */
final readonly class ReadPlugin
{
    /**
     * @param  PluginResources  $resources  Makes the answer.
     */
    public function __construct(private PluginResources $resources) {}

    /**
     * Read it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return Plugin|Refusal A refusal with code `permissionMissing` for one of which the caller may be shown
     *                        nothing.
     */
    public function __invoke(Request $request, InstalledPlugin $pluginId): Plugin|Refusal
    {
        return $this->resources->one($pluginId, Caller::of($request)) ?? RecordPermissions::notPermitted($request, Permission::SystemPluginSettingView);
    }
}
