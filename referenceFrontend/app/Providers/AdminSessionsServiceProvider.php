<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for sign-in sessions (docs/design.md SEC-21, SEC-61): one menu entry, resetting another
 * person's second factor, offered to a person the API says may. The person's own sessions and tokens keep
 * their page, and are not an entry of the admin menu: they are the person's own, reached from the account
 * menu's "Sign-in and security" in every area, which leads to the member's security pages. A person manages
 * their own sign-in through the own relationship, which no role gives, so listPersonPermissions never lists
 * it; the API still decides each call. The routes are routes/web/adminSessions.php, which the application
 * loads with every route file.
 */
final class AdminSessionsServiceProvider extends ServiceProvider
{
    /** Where the second factor resets stand in the menu's People group, after the memberships. */
    public const int POSITION = 66;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Reset a second factor', 'admin.sessions.resets', self::POSITION + 1, PermissionKey::MembersSecondFactorReset))->in(AdminMenuGroup::People));
        });
    }
}
