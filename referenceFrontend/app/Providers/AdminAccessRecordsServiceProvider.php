<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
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
 * The access record screen's part of the admin screens: its menu entry, under Access after the tools and
 * the areas, offered to a person who may read the access record, and its list's declaration
 * ({@see AccessRecordList}). Its page is given what its last form left ({@see FormFaults}): a refusal of
 * Export or of a saved view's form. Its route is routes/web/adminAccessRecords.php.
 */
final class AdminAccessRecordsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu: after the areas. */
    public const int POSITION = AdminPlacesServiceProvider::POSITION + 2;

    /**
     * Add the menu entry, and the list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Access record', 'admin.accessRecords', 10, PermissionKey::AccessRecordView))->in(AdminMenuGroup::Access));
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
