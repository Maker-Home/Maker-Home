<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for roles: their menu entry, offered to a person the API says may view the roles
 * (docs/design.md PRM-3, PRM-8). The routes are routes/web/adminRoles.php, which the application loads
 * with every route file.
 */
final class AdminRolesServiceProvider extends ServiceProvider
{
    /** Where the roles stand in the menu. */
    public const int POSITION = 60;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Roles', 'admin.roles.index', 90, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView))->in(AdminMenuGroup::SetUp));
        });
    }
}
