<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * Onboarding (docs/design.md MEM-22, POR-12), at `/portal/onboarding` (routes/web/portalOnboarding.php), as
 * an entry of the member's menu along the bar, right after Teaching. The entry is for everyone signed in,
 * so the offline page draws it too, greyed as every entry is there; a person who may not record an ID
 * check finds it drawn disabled with the kit's sentence, since that is what the tool is for. Each of its
 * views is given what its last form left ({@see FormFaults}).
 */
final class PortalOnboardingServiceProvider extends ServiceProvider
{
    /** Where the page stands in the member's menu: right after Teaching. */
    public const int PORTAL_POSITION = PortalTeachingServiceProvider::PORTAL_POSITION + 1;

    /**
     * Add the page to the member's menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Onboarding', 'portal.onboarding', self::PORTAL_POSITION, permission: PermissionKey::MembersIdentityCheckRecord));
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
