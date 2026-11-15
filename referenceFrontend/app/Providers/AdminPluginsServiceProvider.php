<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for plugins (docs/design.md ADM-4, R575): their menu entry, offered to a person the
 * API says may be shown something of a plugin: its settings, or an import source's runs. Their routes are
 * routes/web/adminPlugins.php and, for an import source's runs under its page, routes/web/adminImports.php,
 * loaded with the others.
 */
final class AdminPluginsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu. */
    public const int POSITION = 80;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Plugins', 'admin.plugins', self::POSITION, PermissionKey::SystemPluginView, PermissionKey::SystemImportView))->in(AdminMenuGroup::Connections));
        });
    }
}
