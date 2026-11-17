<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens for pages (docs/design.md CNT-1 to CNT-4): the Pages screen, a page with its files,
 * its forms and its versions, in routes/web/adminPages.php. The menu offers the Pages screen in the
 * group Messages and pages, after Notifications, to a person who may see every page.
 */
final class AdminPagesServiceProvider extends ServiceProvider
{
    /** Where the Pages screen stands in its group: after Notifications. */
    public const int POSITION = 88;

    /**
     * Add the Pages screen to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Pages', 'admin.pages.index', self::POSITION, PermissionKey::MessagesPageViewAll))->in(AdminMenuGroup::MessagesAndPages));
        });
    }

    /**
     * Give the page screens what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.pages.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
