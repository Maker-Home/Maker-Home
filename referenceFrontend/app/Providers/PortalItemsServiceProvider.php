<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Portal\PortalRecurring;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The member's Store (docs/design.md POR-20, SVC-2, SVC-8), at `/portal/store`
 * (routes/web/portalStore.php), as an entry of the member's menu along the bar, at the place the phase 2
 * plan gives it (its appendix C): after Payments. The page that buys an item and the page that says
 * what came of its charge are reached from it and have no entry. What of a person recurs, which the card
 * Recurring draws on the Store, the Membership page and the Payments page, is read once a request.
 */
final class PortalItemsServiceProvider extends ServiceProvider
{
    /** Where the page stands in the member's menu: after Payments. */
    public const int PORTAL_POSITION = 30;

    /**
     * Add the page to the member's menu, and read what recurs once a request.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->scoped(PortalRecurring::class);
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Store', 'portal.store', self::PORTAL_POSITION));
        });
    }
}
