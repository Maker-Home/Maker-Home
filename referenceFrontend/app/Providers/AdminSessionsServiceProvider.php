<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for sign-in sessions: two menu entries, the person's own sessions and tokens,
 * offered to every signed-in person, and resetting another person's second factor, offered to a person
 * the API says may (docs/design.md SEC-21, SEC-61). A person manages their own sign-in through the own
 * relationship, which no role gives, so listPersonPermissions never lists it; the API still decides
 * each call. The routes are
 * routes/web/adminSessions.php, which the application loads with every route file.
 */
final class AdminSessionsServiceProvider extends ServiceProvider
{
    /** Where the sessions stand in the menu. */
    public const int POSITION = 66;

    /**
     * Add the menu entries.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add(new AdminMenuEntry('Sign-in sessions', 'admin.sessions.index', self::POSITION));
            $menu->add(new AdminMenuEntry('Second factor resets', 'admin.sessions.resets', self::POSITION + 1, PermissionKey::MembersSecondFactorReset));
        });
    }
}
