<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Home\Changelog;
use App\Support\Admin\Home\HomeNumbers;
use App\Support\Admin\Home\HomeShortcuts;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Session\Session;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The admin screens' frame: one menu for the application, which the admin layout is given in its groups
 * with the entries the API says the person may use, and the home page's own entry, which stands alone above
 * the groups. Each admin screen's package adds its entry the same way, in its own service provider, naming
 * its group, and adds its shortcuts and tiles to the home's ({@see HomeShortcuts}, {@see HomeNumbers})
 * the same way. The layout is also told who is signed in, for the account menu, and whether to draw the switch
 * to the member's pages. What every screen leans on is bound here: who is signed in and what they may do,
 * and the organization's name and clock, each asked of the API once a request; and the home's What's new
 * band's one file, the checkout's `storage/app/changelog.json`, which `mh changelog` writes from git on the
 * host, where the frontend reads it through its mounted folder.
 */
final class AdminServiceProvider extends ServiceProvider
{
    /**
     * Make the menu, the registered lists, and the home's shortcuts and tiles, one for the application, with the home page's entry, and who is signed in, the reports they may run and the
     * organization's clock one for each request.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(AdminMenu::class);
        $this->app->singleton(ListRegistry::class);
        $this->app->singleton(HomeShortcuts::class);
        $this->app->singleton(HomeNumbers::class);
        $this->app->scoped(CurrentPerson::class);
        $this->app->scoped(OrganizationTime::class);
        $this->app->bind(Changelog::class, static fn (Application $app): Changelog => new Changelog(
            $app->basePath('storage/app/changelog.json'),
            $app->make(ClockInterface::class),
            $app->make(LoggerInterface::class),
        ));
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Home', 'admin.home'))->in(AdminMenuGroup::Alone));
        });
    }

    /**
     * Give the admin layout the menu the person is offered, in its groups with the one that holds the page
     * open; whether to draw the switch, which is drawn only for a person the API says holds a permission
     * a role gives, beyond what their standing gives, so has something on both sides (POR-16); and the
     * person's name and sign-in address for the account menu, as the read of who is calling answers them
     * (API-25), or none where it does not. Give the forms of a list's saved views what their last sending
     * left.
     */
    public function boot(): void
    {
        View::composer('admin.lists.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
        View::composer('components.layouts.admin', static function (BladeView $view): void {
            $person = app(CurrentPerson::class);
            $view->with([
                'adminMenu' => app(AdminMenu::class)->sectionsFor(
                    $person->allows(...),
                    app(Router::class)->currentRouteName(),
                ),
                'showsSwitch' => $person->hasRolePermission(),
                'accountName' => $person->name(),
                'accountAddress' => $person->signInAddress(),
                'accountPhoto' => $person->photo(),
            ]);
        });
    }
}
