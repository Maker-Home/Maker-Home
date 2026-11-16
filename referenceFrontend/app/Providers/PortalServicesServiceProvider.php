<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The member's Services page (docs/design.md POR-6, SVC-2, SVC-8), at `/portal/services`
 * (routes/web/portalServices.php), as an entry of the member's menu along the bar, at the place the phase 2
 * plan gives it (its appendix C): after Payments. The page that takes a service and the page that says
 * what came of its charge are reached from it and have no entry.
 */
final class PortalServicesServiceProvider extends ServiceProvider
{
    /** Where the page stands in the member's menu: after Payments. */
    public const int PORTAL_POSITION = 30;

    /**
     * Add the page to the member's menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Services', 'portal.services', self::PORTAL_POSITION));
        });
    }
}
