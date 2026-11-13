<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Moments;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens' frame: one menu for the application, which the admin layout is given with the
 * entries the API says the person may use, and the home page's own entry. Each admin screen's package
 * adds its entry the same way, in its own provider. What every screen leans on is bound here: who is
 * signed in and what they may do, and the organization's clock, each asked of the API once a request.
 */
final class AdminServiceProvider extends ServiceProvider
{
    /** Where the home page stands in the menu: first. */
    public const int HOME_POSITION = 0;

    /**
     * Make the menu one for the application, with the home page's entry, and who is signed in and the
     * organization's clock one for each request.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(AdminMenu::class);
        $this->app->scoped(CurrentPerson::class);
        $this->app->scoped(Moments::class);
        $this->app->scoped(OrganizationTime::class);
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add(new AdminMenuEntry('Home', 'admin.home', self::HOME_POSITION));
        });
    }

    /**
     * Give the admin layout the menu the person is offered.
     */
    public function boot(): void
    {
        View::composer('components.layouts.admin', static function (BladeView $view): void {
            $person = app(CurrentPerson::class);
            $view->with('menu', app(AdminMenu::class)->entriesFor(static fn (PermissionKey $permission): bool => $person->holds($permission)));
        });
    }
}
