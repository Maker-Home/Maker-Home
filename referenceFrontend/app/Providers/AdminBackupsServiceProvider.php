<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The status and backups screen's part of the admin screens: its menu entry, offered to a person who may see the state of the backups.
 * Its route is routes/web/adminBackups.php.
 */
final class AdminBackupsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu. */
    public const int POSITION = 74;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Backups', 'admin.backups', self::POSITION, PermissionKey::SystemBackupView))->in(AdminMenuGroup::System));
        });
    }
}
