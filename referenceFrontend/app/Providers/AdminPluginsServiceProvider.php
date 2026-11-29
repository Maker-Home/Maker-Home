<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Plugins\InstalledPluginList;
use App\Http\Controllers\Admin\Plugins\PluginImportRunList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for plugins (docs/design.md ADM-4, R575): their menu entry, offered to a person the
 * API says may be shown something of a plugin: its settings, or an import source's runs, and the two lists a
 * page steps through: the plugins, which a plugin's page steps through, and an import source's runs, which a
 * run's page steps through. Their routes are routes/web/adminPlugins.php and, for an import source's runs under its page, routes/web/adminImports.php,
 * loaded with the others.
 */
final class AdminPluginsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu. */
    public const int POSITION = 80;

    /**
     * Add the menu entry, and register the two lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(InstalledPluginList::declaration());
            $lists->add(PluginImportRunList::declaration());
        });
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Plugins', 'admin.plugins', 10, 'listPlugins'))->in(AdminMenuGroup::System));
        });
    }
}
