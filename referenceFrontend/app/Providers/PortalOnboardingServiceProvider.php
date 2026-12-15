<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Portal\OnboardingRosterScreen;
use App\Support\Admin\FormFaults;
use App\Support\Portal\OnboardingPermissions;
use App\Support\Portal\RosterScreens;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * Onboarding (docs/design.md MEM-22, POR-12), at `/portal/onboarding` (routes/web/portalOnboarding.php). It is
 * no entry of the member's menu, and its pages mark none: Orientation in the Utilities card of the home opens
 * it (POR-22, {@see PortalTeachingServiceProvider}), for a person who holds any of the permissions the steps
 * act with ({@see OnboardingPermissions}), however limited. Each of its
 * views is given what its last form left ({@see FormFaults}). A class of an Onboarding program draws its
 * people as the tool's rows, by the screen it adds for the roster type `onboarding` ({@see RosterScreens}).
 */
final class PortalOnboardingServiceProvider extends ServiceProvider
{
    /** The key of the roster type whose classes the tool's rows draw. */
    public const string ROSTER_TYPE = 'onboarding';

    /**
     * Add the screen of a class of an Onboarding program.
     */
    #[\Override]
    public function register(): void
    {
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
