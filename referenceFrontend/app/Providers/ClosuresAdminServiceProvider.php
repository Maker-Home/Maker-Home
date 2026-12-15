<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Closures\ClosureList;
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
 * The admin screens for closures (docs/design.md EVT-27), in routes/web/adminClosures.php: the menu entry
 * Closures, last of the sessions' own in the group Events, offered to a person the API says may read
 * closures (`events.closure.view`), and the list of closures' declaration ({@see ClosureList}), so a
 * closure's page steps through it. The list and a closure's page are given what their last form left
 * ({@see FormFaults}); the pages that declare one are drawn with their refusal in place, and are given
 * nothing from the session.
 */
final class ClosuresAdminServiceProvider extends ServiceProvider
{
    /**
     * Add the menu entry, and the list of closures to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Closures', 'admin.closures.index', 45, 'listClosures'))->in(AdminMenuGroup::ProgramsAndSessions));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(ClosureList::declaration());
        });
    }

    /**
     * Give the list, a closure's page and the form that lifts it what their last form left.
     */
    public function boot(): void
    {
        View::composer(['admin.closures.index', 'admin.closures.show', 'admin.closures.lift'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
