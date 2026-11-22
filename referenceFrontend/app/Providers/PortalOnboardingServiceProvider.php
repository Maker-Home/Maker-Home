<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Portal\OnboardingRosterScreen;
use App\Support\Admin\FormFaults;
use App\Support\Portal\OnboardingPermissions;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use App\Support\Portal\RosterScreens;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * Onboarding (docs/design.md MEM-22, POR-12), at `/portal/onboarding` (routes/web/portalOnboarding.php), as
 * an entry of the member's menu along the bar, right after My registrations. The entry is for everyone signed in,
 * so the offline page draws it too, greyed as every entry is there; a person who holds none of the
 * permissions the steps act with ({@see OnboardingPermissions}), however limited, finds it drawn disabled
 * with the kit's sentence. Each of its
 * views is given what its last form left ({@see FormFaults}). A class of an Onboarding course draws its
 * people as the tool's rows, by the screen it adds for the roster type `onboarding` ({@see RosterScreens}).
 */
final class PortalOnboardingServiceProvider extends ServiceProvider
{
    /** Where the page stands in the member's menu: right after My registrations. */
    public const int PORTAL_POSITION = RegistrationsServiceProvider::PORTAL_POSITION + 1;

    /** The key of the roster type whose classes the tool's rows draw. */
    public const string ROSTER_TYPE = 'onboarding';

    /**
     * Add the page to the member's menu, and the screen of a class of an Onboarding course.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Onboarding', 'portal.onboarding', self::PORTAL_POSITION, permission: OnboardingPermissions::STEPS));
        });
        $this->callAfterResolving(RosterScreens::class, static function (RosterScreens $screens): void {
            $screens->add(self::ROSTER_TYPE, OnboardingRosterScreen::class);
        });
    }

    /**
     * Give the pages and their forms what their last form left.
     */
    public function boot(): void
    {
        View::composer('portal.onboarding.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
