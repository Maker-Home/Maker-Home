<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\NoShows\BlockList;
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
 * The admin's no-shows (docs/design.md EVT-21), in routes/web/adminNoShows.php. Its entry stands in the
 * Events group after Class demand, offered to a person who may read blocks from registering, and the
 * list of blocks registers its declaration ({@see BlockList}). Each page, and the No-shows card of a
 * person's page, is given what its last form left ({@see FormFaults}).
 */
final class NoShowsAdminServiceProvider extends ServiceProvider
{
    /** Where No-shows stands in the Events group: after Class demand. */
    public const int POSITION = 30;

    /**
     * Add No-shows to the menu, and its list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('No-shows', BlockList::ROUTE, self::POSITION, PermissionKey::EventsRegistrationBlockView))->in(AdminMenuGroup::Events));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(BlockList::declaration());
        });
    }

    /**
     * Give the pages of the no-shows what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.noShows.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
