<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screen of the readers: its menu entry in the Access group, offered to a person the API says
 * may view the keys, since a reader is a key that makes access checks (docs/design.md R576, API-22). The
 * routes are routes/web/adminReaders.php, which the application loads with every route file.
 */
final class AdminReadersServiceProvider extends ServiceProvider
{
    /** Where the readers stand in the menu. */
    public const int POSITION = 10;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Readers', 'admin.readers.index', self::POSITION, PermissionKey::SystemIntegrationKeyView))->in(AdminMenuGroup::Access));
        });
    }
}
