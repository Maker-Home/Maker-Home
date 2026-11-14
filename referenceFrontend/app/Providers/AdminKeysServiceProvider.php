<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for integration keys: their menu entry, offered to a person the API says may view
 * the keys (docs/design.md API-22, PRM-12). The routes are routes/web/adminKeys.php, which the application
 * loads with every route file.
 */
final class AdminKeysServiceProvider extends ServiceProvider
{
    /** Where the keys stand in the menu. */
    public const int POSITION = 62;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Integration keys', 'admin.keys.index', self::POSITION, PermissionKey::SystemIntegrationKeyView))->in(AdminMenuGroup::Connections));
        });
    }
}
