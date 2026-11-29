<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Settings\SettingList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The settings screens' part of the admin screens: their menu entry, offered to a person who may view
 * the settings, and the list of settings, which a setting's page steps through. Their routes are
 * routes/web/adminSettings.php.
 */
final class AdminSettingsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu. */
    public const int POSITION = 70;

    /**
     * Add the menu entry, and register the list of settings.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(SettingList::declaration());
        });
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Settings', 'admin.settings', 110, 'listSettings'))->in(AdminMenuGroup::SetUp));
        });
    }
}
