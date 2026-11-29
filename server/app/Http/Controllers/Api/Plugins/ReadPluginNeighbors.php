<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Plugins\ReadPluginNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Http\Resources\Plugins\Plugin;
use App\Services\Integrations\PluginListing;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Read where a plugin stands in the list of installed plugins (docs/design.md ADM-1, INT-2, R575, SEC-6): the
 * plugins before and after it under the list's own filters and name order, its place and the total, so that a
 * plugin's page can step through the list. The list is the one the caller is given, so a plugin the caller may
 * be shown nothing of is never a neighbor; a plugin that is on whose files are missing is in the list but has no
 * page, so it is never a neighbor either and is not counted. A plugin whose files are missing is not found, and a
 * plugin of which the caller may be shown nothing is refused naming the permission to view plugins' settings,
 * each as reading the plugin answers it. Each neighbor is named by its name, as the list's row gives it. The
 * list is worked out afresh and nothing is kept.
 */
final readonly class ReadPluginNeighbors
{
    /**
     * @param  PluginListing  $listing  The list as the caller is given it.
     */
    public function __construct(private PluginListing $listing) {}

    /**
     * The plugin's place.
     *
     * @param  ReadPluginNeighborsRequest  $request  The list's filters, and the caller.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a plugin of which the caller may
     *                               be shown nothing.
     */
    public function __invoke(ReadPluginNeighborsRequest $request, InstalledPlugin $pluginId): ListNeighbors|Refusal
    {
        $neighbors = $this->listing->neighbors($pluginId, $request->capability()?->capability(), $request->state(), Caller::of($request));
        if ($neighbors === null) {
            return RecordPermissions::notPermitted($request, Permission::SystemPluginSettingView);
        }

        return ListNeighbors::of($neighbors->map(static fn (Plugin $plugin): ListNeighbor => new ListNeighbor($plugin->id, $plugin->name)));
    }
}
