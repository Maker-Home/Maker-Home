<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Places\ToolList;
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
 * The admin screens of tools and areas (docs/design.md ACC-29, ACC-12, D126, D284): their menu entries in
 * the Access group, beside the Hardware page, each shown to a person who may view them, and the list of
 * tools among the registered lists ({@see ToolList}). The routes are routes/web/adminPlaces.php.
 */
final class AdminPlacesServiceProvider extends ServiceProvider
{
    /** Where the tools stand in the menu, the areas after them. */
    public const int POSITION = 11;

    /**
     * Add the menu entries, and the list of tools to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Tools', 'admin.tools.index', 20, PermissionKey::AccessToolView))->in(AdminMenuGroup::Access));
            $menu->add((new AdminMenuEntry('Areas', 'admin.areas.index', 30, PermissionKey::AccessAreaView))->in(AdminMenuGroup::Access));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(ToolList::declaration());
        });
    }

    /**
     * Give the pages of tools, areas and moving hardware what a refused form left.
     */
    public function boot(): void
    {
        View::composer(['admin.places.*', 'admin.hardware.move'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
