<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for providers (docs/design.md ADM-4): their menu entry, offered to a person the API
 * says may list providers. Their routes are routes/web/adminProviders.php, loaded with the others.
 */
final class AdminProvidersServiceProvider extends ServiceProvider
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
            $menu->add(new AdminMenuEntry('Providers', 'admin.providers', self::POSITION, PermissionKey::SystemProviderView));
        });
    }
}
