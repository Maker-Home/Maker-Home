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
 * The admin screens of extra items (docs/design.md SVC-1 to SVC-12), in routes/web/adminItems.php:
 * the Items page with its forms, an item's units, a unit with who holds it, who holds what, one
 * holding, and giving a person an item from their page. The menu offers the Items page in the Set
 * up group to a person who may manage items, see units or list holdings; the other pages are reached
 * from it and from a person's page.
 */
final class AdminItemsServiceProvider extends ServiceProvider
{
    /** Where the Items page stands in the menu, as the phase 2 plan gives it (its appendix C). */
    public const int POSITION = 52;

    /**
     * Add the Items page to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Services', 'admin.items.index', self::POSITION,
                PermissionKey::MoneyItemManage, PermissionKey::MembersItemUnitView, PermissionKey::MembersRecurringItemList))->in(AdminMenuGroup::SetUp));
        });
    }

    /**
     * Give the items pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.items.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
