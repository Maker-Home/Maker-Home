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
 * rate limits (docs/design.md SEC-7). The routes are routes/web/adminLimits.php, which the application
 * loads with every route file.
 */
final class AdminLimitsServiceProvider extends ServiceProvider
{
    /** Where the rate limits stand in the menu. */
    public const int POSITION = 68;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Limits and blocks', 'admin.limits.index', self::POSITION, PermissionKey::SystemRateLimitView))->in(AdminMenuGroup::System));
        });
    }
}
