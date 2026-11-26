<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\ClassDemand\ApplicationsList;
use App\Http\Controllers\Admin\ClassDemand\ClassDemandList;
use App\Http\Controllers\Admin\ClassDemand\OffersList;
use App\Http\Controllers\Admin\ClassDemand\RequestsList;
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
 * person who may list the requests, the offers or the applications. The Demand tab, the people
 * interested in a course, Suggestions, Offers and Applications register their lists' declarations
 * ({@see ClassDemandList}, {@see RequestsList}, {@see OffersList}, {@see ApplicationsList}), so each bar is
 * drawn from them. Each page is given what its last form
 * left ({@see FormFaults}).
 */
final class ClassDemandAdminServiceProvider extends ServiceProvider
{
    /** Where Class demand stands in the Events group: after Courses. */
    public const int POSITION = 25;

    /**
     * Add Class demand to the menu, and its lists to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Class demand', 'admin.classDemand.index', self::POSITION, PermissionKey::EventsDemandView, 'listClassRequests', 'listTeachingOffers', 'listInstructorApplications'))
                ->in(AdminMenuGroup::Events));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(RequestsList::declaration());
            $lists->add(RequestsList::suggestions());
            $lists->add(OffersList::declaration());
            $lists->add(ApplicationsList::declaration());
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
