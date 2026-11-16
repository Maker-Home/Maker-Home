<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\PortalMenuPlace;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The member's Notifications page (docs/design.md NTF-3, POR-9), at `/portal/notifications`
 * (routes/web/portalNotifications.php), as an entry of the account menu, after the profile: how the
 * person is told is one of their own settings.
 */
final class PortalNotificationsServiceProvider extends ServiceProvider
{
    /** Where the page stands in the account menu: after the profile. */
    public const int ACCOUNT_POSITION = 20;

    /**
     * Add the page to the account menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add((new PortalMenuEntry('Notifications', 'portal.notifications', self::ACCOUNT_POSITION))->in(PortalMenuPlace::Account));
        });
    }
}
