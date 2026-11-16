<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\PortalMenuPlace;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The member's Mailing lists page (docs/design.md MSG-5, POR-9), at `/portal/lists`
 * (routes/web/portalMailingLists.php), as an entry of the account menu, after Notifications. The pages an
 * email's link opens, under `/lists`, are reached from the email and have no entry.
 */
final class PortalMailingListsServiceProvider extends ServiceProvider
{
    /** Where the page stands in the account menu: after Notifications. */
    public const int ACCOUNT_POSITION = 30;

    /**
     * Add the page to the account menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add((new PortalMenuEntry('Mailing lists', 'portal.lists', self::ACCOUNT_POSITION))->in(PortalMenuPlace::Account));
        });
    }
}
