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
 * The admin screen of the hardware: its menu entry in the Ops Settings group, after the documents, offered to a person the API says
 * may view the hardware (docs/design.md D38). The routes are routes/web/adminHardware.php, which the
 * application loads with every route file.
 */
final class AdminHardwareServiceProvider extends ServiceProvider
{
    /** Where the hardware stands in its group: after the documents and before the roles. */
    public const int POSITION = 80;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Hardware', 'admin.hardware.index', self::POSITION, PermissionKey::AccessHardwareView))->in(AdminMenuGroup::SetUp));
        });
    }

    /**
     * Give the Hardware page what a refused press left, the refusal of one piece's row, and the forms of what a
     * piece reads, of Update and of Update all their own refusal.
     */
    public function boot(): void
    {
        View::composer(['admin.hardware.index', 'admin.hardware.credentialTypes', 'admin.hardware.update', 'admin.hardware.updateAll'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
