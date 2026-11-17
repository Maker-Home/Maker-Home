<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for rate limits: their menu entry, offered to a person the API says may view the
 * rate limits (docs/design.md SEC-7), and the entry of the public checkout page, offered to a person
 * the API says may pause and resume public checkout (SEC-12). The routes are routes/web/adminLimits.php, which the application
 * loads with every route file.
 */
final class AdminLimitsServiceProvider extends ServiceProvider
{
    /** Where the rate limits stand in the menu. */
    public const int POSITION = 68;

    /** Where public checkout stands in the menu, beside the rate limits. */
    public const int CHECKOUT_POSITION = 69;

    /**
     * Add the menu entries.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Limits and blocks', 'admin.limits.index', self::POSITION, PermissionKey::SystemRateLimitView))->in(AdminMenuGroup::System));
            $menu->add((new AdminMenuEntry('Public checkout', 'admin.limits.checkout', self::CHECKOUT_POSITION, PermissionKey::SystemCheckoutManage))->in(AdminMenuGroup::System));
        });
    }
}
