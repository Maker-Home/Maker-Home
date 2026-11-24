<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\ClassDemand\ClassDemandList;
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
 * Class demand on the admin's side (docs/design.md EVT-17, EVT-18, EVT-20), in
 * routes/web/adminClassDemand.php. Its entry stands in the Events group after Courses, offered to a
 * person who may read the demand, the requests or the offers. The Demand tab registers its list's
 * declaration ({@see ClassDemandList}), so its bar is drawn from it. Each page is given what its last form
 * left ({@see FormFaults}).
 */
final class ClassDemandAdminServiceProvider extends ServiceProvider
{
    /** Where Class demand stands in the Events group: after Courses. */
    public const int POSITION = 25;

    /**
     * Add Class demand to the menu, and its Demand tab's list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Class demand', 'admin.classDemand.index', self::POSITION, PermissionKey::EventsDemandView, PermissionKey::EventsDemandMineView, PermissionKey::EventsClassRequestView, PermissionKey::EventsClassRequestMineView, PermissionKey::EventsTeachingOfferView, PermissionKey::EventsTeachingOfferMineView, PermissionKey::EventsInstructorApplicationView, PermissionKey::EventsInstructorApplicationMineView))
                ->in(AdminMenuGroup::Events));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(ClassDemandList::declaration());
        });
    }

    /**
     * Give the pages of Class demand what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.classDemand.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
