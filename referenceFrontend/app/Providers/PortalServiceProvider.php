<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\PortalMenuPlace;
use App\Http\Controllers\Public\Lists\JoinCards;
use App\Services\Announcements\HomeAnnouncements;
use App\Services\Calendar\CalendarFeed;
use App\Services\Calendar\CalendarPageEvents;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use App\Support\Portal\PortalShell;
use App\Support\Portal\PortalSlots;
use App\Support\Portal\RosterScreens;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The member portal's frame (docs/design.md section 12): one menu, one set of slots and one set of the
 * roster types' screens for the application, which later portal packages add to in their own service providers, the portal's own two
 * entries (the home along the bar, the profile in the account menu under the person's name), the
 * signed-in person as the API answers them, read once a request, and the files of the installable,
 * offline shell. The person's sign-in and security is no entry of the menu: the account menu always ends
 * with it, as the one way to those pages (SEC-2, POR-16). The routes are routes/web/portal.php, behind the
 * sign-in door, and routes/web/portalShell.php, which a browser fetches with nobody signed in.
 */
final class PortalServiceProvider extends ServiceProvider
{
    /** Where the home page stands along the bar: first. */
    public const int HOME_POSITION = 0;

    /** Where the profile stands in the account menu: first. */
    public const int PROFILE_POSITION = 10;

    /**
     * Make the menu, the slots, the roster types' screens and the shell one for the application, and the
     * signed-in person, the page's calendar with the events it read, and the announcements one for each
     * request, so what the home asks is what its cards read; and add the portal's own entries.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PortalMenu::class);
        $this->app->singleton(PortalSlots::class);
        $this->app->singleton(RosterScreens::class);
        $this->app->singleton(PortalShell::class, static fn (): PortalShell => new PortalShell(public_path(), resource_path('views')));
        $this->app->scoped(PortalPerson::class);
        $this->app->scoped(CalendarPageEvents::class);
        $this->app->scoped(CalendarFeed::class);
        $this->app->scoped(HomeAnnouncements::class);
        $this->app->scoped(JoinCards::class);
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Home', 'portal.home', self::HOME_POSITION));
            $menu->add((new PortalMenuEntry('Profile', 'portal.profile', self::PROFILE_POSITION))->in(PortalMenuPlace::Account));
        });
    }

    /**
     * Give the member's layout the menu and the signed-in person, from which it draws the bar, the account
     * menu and, for a person the API says has anything in the admin area, the switch to the admin pages.
     * The layout asks nothing of either on the offline page.
     */
    public function boot(): void
    {
        View::composer('components.layouts.portal', static function (BladeView $view): void {
            $view->with('portalMenu', app(PortalMenu::class));
            $view->with('portalPerson', app(PortalPerson::class));
        });
    }
}
