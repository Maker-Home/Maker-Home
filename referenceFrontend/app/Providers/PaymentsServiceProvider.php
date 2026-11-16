<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The member's Payments page (docs/design.md POR-6, PAY-36), at `/portal/payments`
 * (routes/web/portalPayments.php), as an entry of the member's menu, at the place the phase 2 plan gives
 * the member's account (its appendix C). The checkout under `/checkout` and the pay link's pages under
 * `/pay` are reached from pages and messages, and have no entry.
 */
final class PaymentsServiceProvider extends ServiceProvider
{
    /** Where the page stands in the member's menu: after the profile. */
    public const int PORTAL_POSITION = 20;

    /**
     * Add the page to the member's menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Payments', 'portal.payments', self::PORTAL_POSITION));
        });
    }
}
