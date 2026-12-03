<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Store\ItemRecurringList;
use App\Http\Controllers\Admin\Store\StoreList;
use App\Http\Controllers\Admin\Store\UnitList;
use App\Http\Controllers\Admin\Store\UnitsBoardList;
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
 * the Items page with its forms, an item's units, the units board (SVC-14), a unit with who holds it, who holds what, one
 * holding, and giving a person an item from their page. The menu offers the Items page in the Set
 * up group to every admin, since its read, listItems, answers anyone, and the page draws what may
 * change, and the units and holdings it may not read, disabled; the other pages are reached
 * from it and from a person's page. An item's page holds the list of its recurring items, which is
 * registered with the admin lists.
 */
final class AdminItemsServiceProvider extends ServiceProvider
{
    /** Where the Items page stands in the menu, as the phase 2 plan gives it (its appendix C). */
    public const int POSITION = 52;

    /**
     * Add the Items page and the units board to the menu, the board drawn disabled for a person who may not
     * list units, and register the Store's list, the list of an item's units, the list of its recurring items
     * and the board's bar.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Store', 'admin.store.index', 20, 'listItems'))->in(AdminMenuGroup::SetUp));
            $menu->add((new AdminMenuEntry('Units', 'admin.store.units', 21, 'listItemUnits'))->in(AdminMenuGroup::SetUp));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(StoreList::declaration());
            $lists->add(UnitList::declaration());
            $lists->add(ItemRecurringList::declaration());
            $lists->add(UnitsBoardList::declaration());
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
