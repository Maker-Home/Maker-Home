<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screen of the hardware: its menu entry in the Access group, offered to a person the API says
 * may view the hardware (docs/design.md D38). The routes are routes/web/adminHardware.php, which the
 * application loads with every route file.
 */
final class AdminHardwareServiceProvider extends ServiceProvider
{
    /** Where the hardware stands in the menu. */
    public const int POSITION = 10;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Hardware', 'admin.hardware.index', self::POSITION, PermissionKey::AccessHardwareView))->in(AdminMenuGroup::Access));
        });
    }
}
