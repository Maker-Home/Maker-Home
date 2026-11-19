<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\System\MigrationList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The System status page's part of the admin screens (docs/design.md ADM-17): its menu entry, offered to
 * a person who may view the jobs, between Jobs and Log, and the declaration of its list of migrations
 * ({@see MigrationList}). Its routes are routes/web/adminSystem.php.
 */
final class AdminSystemStatusServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu. */
    public const int POSITION = 65;

    /**
     * Add the menu entry, and the list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('System status', MigrationList::ROUTE, self::POSITION, PermissionKey::SystemJobView))->in(AdminMenuGroup::System));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(MigrationList::declaration());
        });
    }
}
