<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The member's Manage membership (docs/design.md MEM-9, POR-6), at `/portal/membership`
 * (routes/web/portalMembership.php), as an entry of the member's menu along the bar, just before Payments. The
 * page that says what canceling means is reached from it and has no entry.
 */
final class PortalMembershipServiceProvider extends ServiceProvider
{
    /** Where the page stands in the member's menu: just before Payments. */
    public const int PORTAL_POSITION = PaymentsServiceProvider::PORTAL_POSITION - 1;

    /**
     * Add the page to the member's menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Membership', 'portal.membership', self::PORTAL_POSITION));
        });
    }
}
