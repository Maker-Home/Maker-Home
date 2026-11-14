<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The jobs screens' part of the admin screens: their menu entry, offered to a person who may view the
 * jobs. Their routes are routes/web/adminJobs.php.
 */
final class AdminJobsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu. */
    public const int POSITION = 71;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Jobs', 'admin.jobs', self::POSITION, PermissionKey::SystemJobView))->in(AdminMenuGroup::System));
        });
    }
}
