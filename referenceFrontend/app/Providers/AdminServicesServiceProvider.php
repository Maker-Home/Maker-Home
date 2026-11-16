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
 * The admin screens of extra services (docs/design.md SVC-1 to SVC-12), in routes/web/adminServices.php:
 * the Services page with its forms, a service's units, a unit with who holds it, who holds what, one
 * holding, and giving a person a service from their page. The menu offers the Services page in the Set
 * up group to a person who may manage services, see units or list holdings; the other pages are reached
 * from it and from a person's page.
 */
final class AdminServicesServiceProvider extends ServiceProvider
{
    /** Where the Services page stands in the menu, as the phase 2 plan gives it (its appendix C). */
    public const int POSITION = 52;

    /**
     * Add the Services page to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Services', 'admin.services.index', self::POSITION,
                PermissionKey::MoneyServiceManage, PermissionKey::MembersServiceUnitView, PermissionKey::MembersServiceHoldingList))->in(AdminMenuGroup::SetUp));
        });
    }

    /**
     * Give the services pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.services.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
