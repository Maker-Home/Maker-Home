<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Hardware\PresenceWords;
use Illuminate\Support\ServiceProvider;

/**
 * The admin's Who's here page: its menu entry in the Access group, between the access record and the
 * tools, offered to a person the API says may read who is in the building (docs/design.md SEC-67) and
 * drawn disabled for anyone else. The route is routes/web/adminPresences.php, which the application loads
 * with every route file.
 */
final class AdminPresenceServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the Access group: after the access record, before the tools. */
    public const int POSITION = 15;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry(PresenceWords::TITLE, 'admin.presences', self::POSITION, PermissionKey::AccessPresenceView))->in(AdminMenuGroup::Access));
        });
    }
}
