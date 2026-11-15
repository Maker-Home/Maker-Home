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
 * The admin screens' plans and memberships (docs/design.md MEM-3, MEM-6, MEM-11, MIG-25): plans listed,
 * made and changed, memberships listed and read, and a membership assigned, in
 * routes/web/adminMemberships.php. The menu offers the plans to a person who may see them and the
 * memberships to a person who may list them. Each page is given what its last form left
 * ({@see FormFaults}).
 */
final class MembershipsAdminServiceProvider extends ServiceProvider
{
    /** Where the memberships stand in the menu. */
    public const int MEMBERSHIPS_POSITION = 30;

    /** Where the plans stand in the menu: in the People group, right after the memberships. */
    public const int PLANS_POSITION = 31;

    /**
     * Add the memberships and the plans to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Memberships', 'admin.memberships.index', self::MEMBERSHIPS_POSITION, PermissionKey::MembersMembershipList))->in(AdminMenuGroup::People));
            $menu->add((new AdminMenuEntry('Plans', 'admin.plans.index', self::PLANS_POSITION, PermissionKey::MembersPlanView))->in(AdminMenuGroup::People));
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
