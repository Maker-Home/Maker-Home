<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The family account (docs/design.md MEM-2, PRM-15), at `/portal/household`
 * (routes/web/portalHousehold.php), as an entry of the member's menu along the bar, just after Membership
 * and before Payments, at Payments' position, where its name sorts first. It is offered
 * to everyone signed in, since whether a person is on a household is read from their own record, which
 * the menu does not ask for on every page; the page tells a person on none that they are on none. The page
 * of one person on the account is reached from it and has no entry.
 */
final class PortalHouseholdServiceProvider extends ServiceProvider
{
    /** Where the page stands in the member's menu: beside Payments, which its name sorts before. */
    public const int PORTAL_POSITION = PaymentsServiceProvider::PORTAL_POSITION;

    /**
     * Add the page to the member's menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Family account', 'portal.household', self::PORTAL_POSITION));
        });
    }
}
