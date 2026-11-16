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
 * The admin screens of tools, areas and shops (docs/design.md ACC-29, ACC-12, D126): their menu entries
 * in the Access group, beside the Hardware page, each shown to a person who may view them. The routes are
 * routes/web/adminPlaces.php and routes/web/adminShops.php.
 */
final class AdminPlacesServiceProvider extends ServiceProvider
{
    /** Where the tools stand in the menu, the areas and the shops after them. */
    public const int POSITION = 11;

    /**
     * Add the menu entries.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Tools', 'admin.tools.index', self::POSITION, PermissionKey::AccessToolView))->in(AdminMenuGroup::Access));
            $menu->add((new AdminMenuEntry('Areas', 'admin.areas.index', self::POSITION + 1, PermissionKey::AccessAreaView))->in(AdminMenuGroup::Access));
            $menu->add((new AdminMenuEntry('Shops', 'admin.shops.index', self::POSITION + 2, PermissionKey::AccessShopView))->in(AdminMenuGroup::Access));
        });
    }

    /**
     * Give the pages of tools, areas, shops and moving hardware what a refused form left.
     */
    public function boot(): void
    {
        View::composer(['admin.places.*', 'admin.shops.*', 'admin.hardware.move'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
