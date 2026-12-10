<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin's Plugin interfaces page: its menu entry, second in the Developer group, offered to everyone signed
 * in, since the one operation behind it, listPluginInterfaces, is public (docs/design.md INT-19, ADM-20). The
 * routes are routes/web/adminPluginInterfaces.php, which the application loads with every route file.
 */
final class AdminPluginInterfacesServiceProvider extends ServiceProvider
{
    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Plugin interfaces', 'admin.pluginInterfaces', 15))->in(AdminMenuGroup::Developer));
        });
    }
}
