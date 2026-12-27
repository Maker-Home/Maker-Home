<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Plugins\PluginOwnSections;
use App\Http\Resources\Plugins\PluginSection;
use App\Services\Integrations\PluginPages;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PluginSectionInPath;
use App\Support\Refusal;

/**
 * Read one section a plugin describes of its page (INT-6, API-5): an admin screen calls it for another
 * page of a table, by the cursors the read of the plugin gave, or to draw one section again. A table is
 * answered a page at a time; a section of another type whole.
 *
 * A section the caller may not be shown, or a key of none, is refused naming the permission to view
 * plugins' settings, as reading the plugin refuses a caller shown nothing.
 */
final readonly class ReadPluginSection
{
    /**
     * @param  PluginPages  $pages  The sections the caller may be shown.
     * @param  PluginOwnSections  $sections  A section as the contract gives it.
     */
    public function __construct(
        private PluginPages $pages,
        private PluginOwnSections $sections,
    ) {}

    /**
     * Read it.
     *
     * @param  PagedListRequest  $request  The page of a table.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @param  PluginSectionInPath  $sectionKey  The section the path named, of the plugin before it.
     * @return PluginSection|Refusal A refusal with code `permissionMissing` for a section the caller may not
     *                               be shown, or of none; `invalidArgument` for a cursor this table did not
     *                               give; `unavailable` where the plugin faulted.
     */
    public function __invoke(PagedListRequest $request, InstalledPlugin $pluginId, PluginSectionInPath $sectionKey): PluginSection|Refusal
    {
        $caller = Caller::of($request);
        $shown = $this->pages->listShown($pluginId, $caller);
        if ($shown instanceof Refusal) {
            return $shown;
        }
        foreach ($shown as $section) {
            if ($section->key === $sectionKey->key) {
                return $this->sections->one($section, $pluginId, $caller, $request->page());
            }
        }

        return RecordPermissions::notPermitted($request, Permission::SystemPluginSettingView);
    }
}
