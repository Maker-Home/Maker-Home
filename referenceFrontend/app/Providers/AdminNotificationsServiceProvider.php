<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Notifications\NotificationList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for the catalogue of notifications (docs/design.md NTF-1): their menu entry,
 * offered to a person the API says may read the catalogue, and the list of notifications, which a
 * notification's page steps through. Their routes are routes/web/adminNotifications.php, loaded with the others.
 */
final class AdminNotificationsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu. */
    public const int POSITION = 86;

    /**
     * Add the menu entry, and register the list of notifications.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(NotificationList::declaration());
        });
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Notifications', 'admin.notifications', 80, 'listNotifications'))->in(AdminMenuGroup::Communications));
        });
    }
}
