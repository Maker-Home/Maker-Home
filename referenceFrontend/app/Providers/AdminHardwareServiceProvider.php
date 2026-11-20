<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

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
            $menu->add((new AdminMenuEntry('Hardware', 'admin.hardware.index', 40, PermissionKey::AccessHardwareView))->in(AdminMenuGroup::Access));
        });
    }

    /**
     * Give the Hardware page what a refused press left, the refusal of one piece's row, and the form of what a
     * piece reads its own refusal.
     */
    public function boot(): void
    {
        View::composer(['admin.hardware.index', 'admin.hardware.credentialTypes'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
