<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for hooks and webhooks (docs/design.md ADM-5, OPS-13): their three menu entries,
 * each offered to a person the API says holds the permission its list asks. Their routes are
 * routes/web/adminHooks.php, loaded with the others.
 */
final class AdminHooksServiceProvider extends ServiceProvider
{
    /** Where the entries stand in the menu, one after another. */
    public const int POSITION = 82;

    /**
     * Add the menu entries.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Outgoing webhooks', 'admin.webhooks', self::POSITION, PermissionKey::SystemWebhookSubscriptionView))->in(AdminMenuGroup::Connections));
            $menu->add((new AdminMenuEntry('Webhook deliveries', 'admin.webhookDeliveries', self::POSITION + 1, PermissionKey::SystemWebhookDeliveryView))->in(AdminMenuGroup::Connections));
            $menu->add((new AdminMenuEntry('Incoming webhooks', 'admin.incomingWebhooks', self::POSITION + 2, PermissionKey::SystemIncomingWebhookView))->in(AdminMenuGroup::Connections));
        });
    }
}
