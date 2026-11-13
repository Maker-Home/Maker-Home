<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens' frame: one menu for the application, which the admin layout is given, and the
 * home page's own entry. Each admin screen's package adds its entry the same way, in its own provider.
 */
final class AdminServiceProvider extends ServiceProvider
{
    /** Where the home page stands in the menu: first. */
    public const int HOME_POSITION = 0;

    /**
     * Make the menu one for the application, with the home page's entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(AdminMenu::class);
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add(new AdminMenuEntry('Home', 'admin.home', self::HOME_POSITION));
        });
    }

    /**
     * Give the admin layout the menu.
     */
    public function boot(): void
    {
        View::composer('components.layouts.admin', static function (BladeView $view): void {
            $view->with('menu', app(AdminMenu::class)->entries());
        });
    }
}
