<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Broadcasts\BroadcastsList;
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
 * The admin screens of broadcasts (docs/design.md MSG-4, MSG-5, MSG-7, MSG-8): the list, a broadcast's page, which
 * is its form while it is a draft, New broadcast and the window that sends it, in routes/web/adminBroadcasts.php. The menu offers the Broadcasts page in
 * the Communications group, after the mailing lists, to a person who may read broadcasts, and the list of
 * broadcasts registers its declaration (docs/design.md ADM-1).
 */
final class AdminBroadcastsServiceProvider extends ServiceProvider
{
    /** Where the Broadcasts page stands in its group: after the notifications and the mailing lists. */
    public const int POSITION = 84;

    /**
     * Add the Broadcasts page to the menu, and register its list.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Broadcasts', 'admin.broadcasts.index', self::POSITION, 'listBroadcasts'))->in(AdminMenuGroup::Communications));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(BroadcastsList::declaration());
        });
    }

    /**
     * Give the broadcast screens what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.broadcasts.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
