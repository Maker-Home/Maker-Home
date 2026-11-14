<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\ApiClient\Person;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens' frame: one menu for the application, which the admin layout is given in its groups
 * with the entries the API says the person may use, and the home page's own entry, which stands alone above
 * the groups. Each admin screen's package adds its entry the same way, in its own service provider, naming
 * its group. The layout is also told who is signed in, for the account menu, and whether to draw the switch
 * to the member's pages. What every screen leans on is bound here: who is signed in and what they may do,
 * and the organization's name and clock, each asked of the API once a request.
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
        $this->app->scoped(OrganizationTime::class);
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Home', 'admin.home', self::HOME_POSITION))->in(AdminMenuGroup::Alone));
        });
    }

    /**
     * Give the admin layout the menu the person is offered, in its groups with the one that holds the page
     * open; whether to draw the switch, which is drawn only for a person the API says holds a permission,
     * so has something on both sides (POR-16); and the person's name and sign-in address for the account
     * menu, as readPerson answers them, or none where it does not.
     */
    public function boot(): void
    {
        View::composer('components.layouts.admin', static function (BladeView $view): void {
            $person = app(CurrentPerson::class);
            $record = app(PortalPerson::class)->record();
            $view->with([
                'adminMenu' => app(AdminMenu::class)->sectionsFor(
                    static fn (PermissionKey $permission): bool => $person->holds($permission),
                    app(Router::class)->currentRouteName(),
                ),
                'showsSwitch' => $person->permissions() !== [],
                'accountName' => $record instanceof Person ? $record->name : null,
                'accountAddress' => $record instanceof Person ? $record->signInAddress : null,
            ]);
        });
    }
}
