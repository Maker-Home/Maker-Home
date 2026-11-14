<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for the catalogue of notifications (docs/design.md NTF-1): their menu entry,
 * offered to a person the API says may read the catalogue. Their routes are
 * routes/web/adminNotifications.php, loaded with the others.
 */
final class AdminNotificationsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu. */
    public const int POSITION = 86;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Notifications', 'admin.notifications', self::POSITION, PermissionKey::MessagesNotificationView))->in(AdminMenuGroup::MessagesAndPages));
        });
    }
}
