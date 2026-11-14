<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The stored log screen's part of the admin screens: its menu entry, offered to a person who may search the log.
 * Its route is routes/web/adminLog.php.
 */
final class AdminLogServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu. */
    public const int POSITION = 73;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Log', 'admin.log', self::POSITION, PermissionKey::SystemLogView))->in(AdminMenuGroup::System));
        });
    }
}
