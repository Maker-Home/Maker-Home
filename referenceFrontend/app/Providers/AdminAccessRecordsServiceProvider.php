<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\AccessRecords\AccessRecordList;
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
 * The access record's part of the admin screens: its menu entry in the Access group, offered to a person who
 * may read the access record, its list's declaration, and the faults its page is given of a saved view's form
 * (ACC-13).
 */
final class AdminAccessRecordsServiceProvider extends ServiceProvider
{
    /**
     * Add the menu entry, and the list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Access record', 'admin.accessRecords', 'listAccessRecords'))->in(AdminMenuGroup::Access));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(AccessRecordList::declaration());
        });
    }

    /**
     * Give the page what its last form left.
     */
    public function boot(): void
    {
        View::composer('admin.accessRecords.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
