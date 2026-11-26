<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Roles\GivenRolesList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for roles: their menu entry, offered to a person the API says may view the roles
 * (docs/design.md PRM-3, PRM-8). The routes are routes/web/adminRoles.php, which the application loads
 * with every route file. The list of who has which role registers its declaration (ADM-1).
 */
final class AdminRolesServiceProvider extends ServiceProvider
{
    /** Where the roles stand in the menu. */
    public const int POSITION = 60;

    /**
     * Add the menu entry, and register the list of who has which role.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Roles', 'admin.roles.index', 90, 'listRoles'))->in(AdminMenuGroup::SetUp));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(GivenRolesList::declaration());
        });
    }
}
