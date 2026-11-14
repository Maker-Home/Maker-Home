<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for clients: their menu entry, offered to a person the API says may view
 * the clients (docs/design.md API-14). The routes are routes/web/adminClients.php, which the application
 * loads with every route file.
 */
final class AdminClientsServiceProvider extends ServiceProvider
{
    /** Where the clients stand in the menu. */
    public const int POSITION = 64;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Clients', 'admin.clients.index', self::POSITION, PermissionKey::SystemClientView))->in(AdminMenuGroup::Connections));
        });
    }
}
