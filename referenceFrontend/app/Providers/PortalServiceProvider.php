<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use App\Support\Portal\PortalShell;
use App\Support\Portal\PortalSlots;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The member portal's frame (docs/design.md section 12): one menu and one set of slots for the
 * application, which later portal packages add to in their own service providers, the portal's own three entries
 * (home, profile, security), the signed-in person as the API answers them, read once a request, and the
 * files of the installable, offline shell. The routes are routes/web/portal.php, behind the sign-in door,
 * and routes/web/portalShell.php, which a browser fetches with nobody signed in.
 */
final class PortalServiceProvider extends ServiceProvider
{
    /** Where the home page stands in the menu: first. */
    public const int HOME_POSITION = 0;

    /** Where the profile stands in the menu. */
    public const int PROFILE_POSITION = 10;

    /** Where the security page stands in the menu: last of the portal's own. */
    public const int SECURITY_POSITION = 90;

    /**
     * Make the menu, the slots and the shell one for the application, the signed-in person one for each
     * request, and add the portal's own entries.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PortalMenu::class);
        $this->app->singleton(PortalSlots::class);
        $this->app->singleton(PortalShell::class, static fn (): PortalShell => new PortalShell(public_path(), resource_path('views')));
        $this->app->scoped(PortalPerson::class);
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Home', 'portal.home', self::HOME_POSITION));
            $menu->add(new PortalMenuEntry('Profile', 'portal.profile', self::PROFILE_POSITION));
            $menu->add(new PortalMenuEntry('Security', 'portal.security', self::SECURITY_POSITION));
        });
    }

    /**
     * Give the portal layout the menu the person is offered.
     */
    public function boot(): void
    {
        View::composer('components.layouts.portal', static function (BladeView $view): void {
            $view->with('portalMenu', app(PortalMenu::class)->entriesFor(app(PortalPerson::class)));
        });
    }
}
