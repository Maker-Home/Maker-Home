<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Notifications\NotificationList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens for the catalogue of notifications (docs/design.md NTF-1): their menu entry,
 * offered to a person the API says may read the catalogue, and the list of notifications, which a
 * notification's page steps through, and what the last form left for the catalogue's page. Their routes
 * are routes/web/adminNotifications.php, loaded with the others.
 */
final class AdminNotificationsServiceProvider extends ServiceProvider
{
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
            $menu->add((new AdminMenuEntry('Notifications', 'admin.notifications', 'listNotifications'))->in(AdminMenuGroup::Communications));
        });
    }

    /**
     * Give the catalogue's page what its last form left: a saved view's refusal, drawn above its bar.
     */
    public function boot(): void
    {
        View::composer('admin.notifications.index', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
