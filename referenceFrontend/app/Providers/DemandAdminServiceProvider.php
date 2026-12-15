<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Demand\ApplicationsList;
use App\Http\Controllers\Admin\Demand\DemandList;
use App\Http\Controllers\Admin\Demand\OffersList;
use App\Http\Controllers\Admin\Demand\RequestsList;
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
 * Demand on the admin's side (docs/design.md EVT-17, EVT-18, EVT-20), in
 * routes/web/adminDemand.php. Its entry stands in the Events group after Programs, offered to a
 * person who may list the requests, the offers or the applications. The Demand tab, the people
 * interested in a program, Suggestions, Offers and Applications register their lists' declarations
 * ({@see DemandList}, {@see RequestsList}, {@see OffersList}, {@see ApplicationsList}), so each bar is
 * drawn from them. Each page is given what its last form
 * left ({@see FormFaults}).
 */
final class DemandAdminServiceProvider extends ServiceProvider
{
    /** Where Demand stands in the Events group: after Programs. */
    public const int POSITION = 25;

    /**
     * Add Demand to the menu, and its lists to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Demand', 'admin.demand.index', self::POSITION, PermissionKey::EventsDemandView, 'listSessionRequests', 'listTeachingOffers', 'listInstructorApplications'))
                ->in(AdminMenuGroup::ProgramsAndSessions));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(RequestsList::declaration());
            $lists->add(RequestsList::suggestions());
            $lists->add(OffersList::declaration());
            $lists->add(ApplicationsList::declaration());
            $lists->add(DemandList::declaration());
        });
    }

    /**
     * Give the Demand pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.demand.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
