<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The settings screens' part of the admin screens: their menu entry, offered to a person who may view
 * the settings. Their routes are routes/web/adminSettings.php.
 */
final class AdminSettingsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu. */
    public const int POSITION = 70;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Settings', 'admin.settings', self::POSITION, PermissionKey::SystemSettingView))->in(AdminMenuGroup::SetUp));
        });
    }
}
