<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Store\ItemRecurringList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens of extra items (docs/design.md SVC-1 to SVC-12), in routes/web/adminItems.php:
 * the Items page with its forms, an item's units, a unit with who holds it, who holds what, one
 * holding, and giving a person an item from their page. The menu offers the Items page in the Set
 * up group to a person who may manage items, see units or list holdings; the other pages are reached
 * from it and from a person's page. An item's page holds the list of its recurring items, which is
 * registered with the admin lists.
 */
final class AdminItemsServiceProvider extends ServiceProvider
{
    /** Where the Items page stands in the menu, as the phase 2 plan gives it (its appendix C). */
    public const int POSITION = 52;

    /**
     * Add the Items page to the menu, and register the list of an item's recurring items.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Store', 'admin.store.index', 20,
                PermissionKey::MoneyItemManage, PermissionKey::MembersItemUnitView, PermissionKey::MembersRecurringItemList))->in(AdminMenuGroup::SetUp));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(ItemRecurringList::declaration());
        });
    }

    /**
     * Give the items pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.store.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
