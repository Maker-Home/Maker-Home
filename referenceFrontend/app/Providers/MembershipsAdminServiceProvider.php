<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Memberships\PlanList;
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
 * The admin screens' plans and memberships (docs/design.md MEM-3, MEM-6, MEM-11, MIG-25): plans listed,
 * made and changed, a membership read and ended, and a membership assigned, in
 * routes/web/adminMemberships.php. The menu offers the plans to every admin, since their read, listPlans, answers anyone: the page draws what it may change disabled for a person who may not. Memberships
 * have no list or menu entry of their own: the list of people is filtered by standing and by plan, and a
 * person's page leads to their membership (ADM-1, D238). Each page is given what its last form left
 * ({@see FormFaults}).
 */
final class MembershipsAdminServiceProvider extends ServiceProvider
{
    /** Where the plans stand in the menu: in the People group, right after the people. */
    public const int PLANS_POSITION = 31;

    /**
     * Add the plans to the menu, and the list of plans to the registered lists ({@see PlanList}), so a
     * plan's page steps through it.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Plans', 'admin.plans.index', 10, 'listPlans'))->in(AdminMenuGroup::SetUp));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(PlanList::declaration());
        });
    }

    /**
     * Give the plan and membership pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.memberships.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
