<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Hooks\IncomingWebhookList;
use App\Http\Controllers\Admin\Hooks\PluginChoices;
use App\Http\Controllers\Admin\Hooks\WebhookDeliveryList;
use App\Http\Controllers\Admin\Hooks\WebhookSubscriptionList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for hooks and webhooks (docs/design.md ADM-5, OPS-13): their menu entry, offered to a
 * person the API says holds the permission its list asks, and the declarations of the list of outgoing
 * webhooks ({@see WebhookSubscriptionList}), the delivery log ({@see WebhookDeliveryList}) and the log of
 * incoming webhooks ({@see IncomingWebhookList}), each stepped through from its records' pages. The plugins
 * the incoming log is filtered by ({@see PluginChoices}) are kept one for each request, so they are read
 * once for the page. Their routes are routes/web/adminHooks.php, loaded with the others.
 */
final class AdminHooksServiceProvider extends ServiceProvider
{
    /** Where the entries stand in the menu, one after another. */
    public const int POSITION = 82;

    /**
     * Add the menu entry, the lists to the registered lists, and the plugins one for each request.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->scoped(PluginChoices::class);
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Webhooks', 'admin.webhooks', 40, 'listWebhookSubscriptions'))->in(AdminMenuGroup::Developer));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(WebhookSubscriptionList::declaration());
            $lists->add(WebhookDeliveryList::declaration());
            $lists->add(IncomingWebhookList::declaration());
        });
    }
}
