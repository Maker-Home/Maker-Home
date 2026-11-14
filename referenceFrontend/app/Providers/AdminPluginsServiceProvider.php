<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for plugins (docs/design.md ADM-4): their menu entry, offered to a person the API
 * says may list plugins. Their routes are routes/web/adminPlugins.php, loaded with the others.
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
            $menu->add((new AdminMenuEntry('Plugins', 'admin.plugins', self::POSITION, PermissionKey::SystemPluginView))->in(AdminMenuGroup::Connections));
        });
    }
}
