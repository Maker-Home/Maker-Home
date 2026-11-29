<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Roles\GivenRolesList;
use App\Http\Controllers\Admin\Roles\RoleList;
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
 * The admin screens for roles: their menu entry, offered to a person the API says may view the roles
 * (docs/design.md PRM-3, PRM-8). The routes are routes/web/adminRoles.php, which the application loads
 * with every route file. The list of roles, which a role's page steps through, and the list of who has which
 * role register their declarations (ADM-1).
 */
final class AdminRolesServiceProvider extends ServiceProvider
{
    /** Where the roles stand in the menu. */
    public const int POSITION = 60;

    /**
     * Add the menu entry, and register the list of roles and the list of who has which role.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Roles', 'admin.roles.index', 90, 'listRoles'))->in(AdminMenuGroup::SetUp));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(RoleList::declaration());
            $lists->add(GivenRolesList::declaration());
        });
    }

    /**
     * Give the pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.roles.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
